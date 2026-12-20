<?php

namespace App\Domains\Transaction\Services;

use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Matches a statement's lines against the transactions Hisabi already has, mostly ones read from SMS, so a
 * statement never counts the same money twice. It only reads: what to do with each line is the caller's.
 *
 * - matched: a transaction of the same amount (to 0.01), dated within a day, at a brand the line names or read
 *   from an SMS (whose merchant may be written differently from the statement's).
 * - unclear: transactions that may be the line, but not one clean match: the same amount within three days,
 *   or several equally good.
 * - new: nothing like it.
 *
 * Each transaction is the match of one line at most. Lines and transactions are paired the closest days first,
 * then at the same brand. A group of lines and transactions that are equally good for one another is paired in
 * order when there are at least as many lines (two coffees of the same price, one SMS each); when there are more
 * transactions than lines, or the pairs cross, which is which isn't clear and every line in the group is unclear.
 *
 * Cost: one query for the transactions over the lines' days, three days either side (with their brand and SMS
 * eager-loaded: three in all), however many lines; then each line looks only at the transactions of about its
 * amount, in memory.
 */
class StatementMatcher
{
    public const MATCHED = 'matched';
    public const NEW = 'new';
    public const UNCLEAR = 'unclear';

    // Statements write cents; transactions are stored to a thousandth
    public const AMOUNT_TOLERANCE = 0.01;

    // A statement may date a card payment a day after the SMS (when it settled), or a day before across time zones
    public const MATCH_DAYS = 1;

    // How far apart a transaction of the same amount may still be the line, too far to say so for sure
    public const NEAR_DAYS = 3;

    /**
     * @param  array<int, array{day: string, amount: float, brand_ids: array<int, int>}>  $lines  by index; day is YYYY-MM-DD
     * @return array<int, array{status: string, transaction: ?Transaction, candidates: array<int, Transaction>}> by the same index
     */
    public function match(array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        $lineDays = array_map(fn (array $line) => self::dayNumber($line['day']), $lines);
        $transactions = $this->transactionsAround(min($lineDays), max($lineDays));

        // By amount in cents, so each line looks only at the transactions of about its amount
        $byCents = [];
        $order = [];
        $dayOf = [];
        foreach ($transactions as $position => $transaction) {
            $byCents[self::cents($transaction->amount)][] = $transaction;
            $order[$transaction->id] = $position;
            $dayOf[$transaction->id] = self::dayNumber($transaction->created_at->format('Y-m-d'));
        }

        // Every transaction that may be each line (near), and how good each clean match would be (tiers): 0 the
        // same day at a brand the line names, 1 the same day from an SMS at another brand, 2 and 3 the same a day apart
        $near = [];
        $tiers = [];
        foreach ($lines as $index => $line) {
            $brandIds = array_flip(array_map('intval', $line['brand_ids']));
            $cents = self::cents($line['amount']);

            for ($bucket = $cents - 2; $bucket <= $cents + 2; $bucket++) {
                foreach ($byCents[$bucket] ?? [] as $transaction) {
                    if (abs($transaction->amount - $line['amount']) > self::AMOUNT_TOLERANCE + 0.000001) {
                        continue;
                    }

                    $days = abs($dayOf[$transaction->id] - $lineDays[$index]);

                    if ($days > self::NEAR_DAYS) {
                        continue;
                    }

                    $near[$index][$transaction->id] = $transaction;
                    $sameBrand = $transaction->brand_id !== null && isset($brandIds[(int) $transaction->brand_id]);

                    if ($days <= self::MATCH_DAYS && ($sameBrand || $transaction->sms !== null)) {
                        $tiers[$index][$transaction->id] = $days * 2 + ($sameBrand ? 0 : 1);
                    }
                }
            }
        }

        [$matched, $taken] = $this->pair($tiers, $near, $order);

        $results = [];
        foreach (array_keys($lines) as $index) {
            if (isset($matched[$index])) {
                $results[$index] = ['status' => self::MATCHED, 'transaction' => $matched[$index], 'candidates' => []];

                continue;
            }

            // What may still be this line: not the match of another
            $candidates = array_values(array_filter($near[$index] ?? [], fn (Transaction $transaction) => ! isset($taken[$transaction->id])));
            usort($candidates, fn (Transaction $a, Transaction $b) => [abs($dayOf[$a->id] - $lineDays[$index]), $order[$a->id]]
                <=> [abs($dayOf[$b->id] - $lineDays[$index]), $order[$b->id]]);

            $results[$index] = $candidates === []
                ? ['status' => self::NEW, 'transaction' => null, 'candidates' => []]
                : ['status' => self::UNCLEAR, 'transaction' => null, 'candidates' => $candidates];
        }

        return $results;
    }

    /**
     * Pairs lines with transactions, best tier first. Within a tier, a group of lines and transactions joined by
     * matches of that tier is paired in order only when every line in it matches every transaction in it (so the
     * lines are alike, and so are the transactions) and there are no more transactions than lines, and none of them
     * is wanted by a line found unclear already. Otherwise each line in it is unclear, and its transactions are
     * held: never paired with a line further on, which might take one that was another line's.
     *
     * @param  array<int, array<int, int>>  $tiers  line index => transaction id => tier
     * @param  array<int, array<int, Transaction>>  $near  line index => transaction id => transaction
     * @param  array<int, int>  $order  transaction id => its place, oldest first
     * @return array{0: array<int, Transaction>, 1: array<int, int>} line index => its match; transaction id => its line
     */
    private function pair(array $tiers, array $near, array $order): array
    {
        $matched = [];
        $taken = [];
        $held = [];
        $unclear = [];

        for ($tier = 0; $tier <= 3; $tier++) {
            $edges = [];
            foreach ($tiers as $index => $byId) {
                if (isset($matched[$index]) || isset($unclear[$index])) {
                    continue;
                }

                foreach ($byId as $id => $lineTier) {
                    if ($lineTier === $tier && ! isset($taken[$id])) {
                        $edges[$index][] = $id;
                    }
                }
            }

            foreach (self::groups($edges) as [$indexes, $ids]) {
                sort($indexes);
                usort($ids, fn (int $a, int $b) => $order[$a] <=> $order[$b]);

                $alike = collect($indexes)->every(fn (int $index) => count($edges[$index]) === count($ids));
                $free = collect($ids)->every(fn (int $id) => ! isset($held[$id]));

                if ($alike && $free && count($ids) <= count($indexes)) {
                    foreach ($ids as $k => $id) {
                        $matched[$indexes[$k]] = $near[$indexes[$k]][$id];
                        $taken[$id] = $indexes[$k];
                    }

                    continue;
                }

                foreach ($indexes as $index) {
                    $unclear[$index] = true;
                }

                foreach ($ids as $id) {
                    $held[$id] = true;
                }
            }
        }

        return [$matched, $taken];
    }

    /**
     * The groups of lines and transactions joined by $edges, each as [line indexes, transaction ids].
     *
     * @param  array<int, array<int, int>>  $edges  line index => transaction ids
     * @return array<int, array{0: array<int, int>, 1: array<int, int>}>
     */
    private static function groups(array $edges): array
    {
        $linesOf = [];
        foreach ($edges as $index => $ids) {
            foreach ($ids as $id) {
                $linesOf[$id][] = $index;
            }
        }

        $seen = [];
        $groups = [];
        foreach (array_keys($edges) as $start) {
            if (isset($seen[$start])) {
                continue;
            }

            $indexes = [];
            $ids = [];
            $queue = [$start];
            $seen[$start] = true;

            while ($queue !== []) {
                $index = array_pop($queue);
                $indexes[] = $index;

                foreach ($edges[$index] as $id) {
                    if (isset($ids[$id])) {
                        continue;
                    }

                    $ids[$id] = $id;

                    foreach ($linesOf[$id] as $other) {
                        if (! isset($seen[$other])) {
                            $seen[$other] = true;
                            $queue[] = $other;
                        }
                    }
                }
            }

            $groups[] = [$indexes, array_values($ids)];
        }

        return $groups;
    }

    /**
     * Every transaction from three days before the first day to three days after the last, oldest first.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Transaction>
     */
    private function transactionsAround(int $firstDay, int $lastDay)
    {
        return Transaction::query()
            ->with(['brand', 'sms:id,transaction_id'])
            ->where('created_at', '>=', self::day($firstDay - self::NEAR_DAYS)->startOfDay())
            ->where('created_at', '<=', self::day($lastDay + self::NEAR_DAYS)->endOfDay())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->values();
    }

    // A day as a whole number, so days apart is a subtraction whatever the months between
    private static function dayNumber(string $day): int
    {
        return intdiv((int) (new DateTimeImmutable("{$day} 00:00:00", new DateTimeZone('UTC')))->format('U'), 86400);
    }

    private static function day(int $number): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', gmdate('Y-m-d', $number * 86400));
    }

    private static function cents(float|string $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
