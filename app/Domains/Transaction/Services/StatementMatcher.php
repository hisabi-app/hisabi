<?php

namespace App\Domains\Transaction\Services;

use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Matches a statement's lines against the transactions Hisabi already has, mostly ones read from SMS, so a
 * statement never counts the same money twice. It only reads: what to do with each line is the caller's.
 *
 * - matched: a transaction of the same amount (to 0.01), dated within a day, at a brand the line names, the leg a
 *   transfer line may cleanly claim (B2, below), or read from an SMS when the line names no brand of its own (its
 *   merchant may be written differently from the statement's; a line that names a brand is never matched to an SMS
 *   at another one, and a transfer line, which names no brand, is never matched to an SMS'd standard transaction
 *   either — it's at most a candidate, same as any other near transaction). A line that says which way the money
 *   moved (out, or in for a credit) is matched only by money that moved that way (movesIn(): a refund stored
 *   negative moved in); one that moved the other way may still be it (an older transaction's direction was guessed
 *   from its brand), so it's at most a candidate, never a clean match.
 * - unclear: transactions that may be the line, but not one clean match: the same amount within three days (an
 *   SMS'd one up to a week before, since a statement never dates a purchase before its SMS), several equally
 *   good, or one that's only free once another line gives up the transaction it took for one of its own.
 * - new: nothing like it, even once a line's taken-but-freeable transactions are considered.
 *
 * B2: a transfer line cleanly claims a leg of the same amount and day only when that leg could really be it, never
 * another transfer's: still waiting for its other side (nobody's claimed it yet); already linked, with the other
 * side on the account the line names (transfer_to/transfer_from) or still on no account (too soon to rule out); or
 * one-sided, when the line itself says "untracked". A line whose own account doesn't resolve (a name Hisabi
 * doesn't have, closed, or its own statement account) matches only a leg still waiting, so it can never silently
 * take a transfer that's already someone else's. transferStates() reads this in one query, run only when the
 * window holds a leg at all.
 *
 * Each transaction is the match of one line at most. Lines and transactions are paired the closest days first,
 * then at the same brand. A group of lines and transactions that are equally good for one another is paired in
 * order when there are at least as many lines (two coffees of the same price, one SMS each); when there are more
 * transactions than lines, or the pairs cross, which is which isn't clear and every line in the group is unclear.
 * Before a line with no transaction left is called new, it's worth checking whether a chain of other lines
 * giving up what they took would reach one nobody took; if so, the line is unclear with that transaction as its
 * candidate (the chain is never actually applied, so the displayed matches don't change).
 *
 * A statement of one account is matched against that account's transactions and those on no account (which the
 * import then puts on it), never another account's.
 *
 * Cost: one query for the transactions over the lines' days (a week before the first day, for an SMS that may
 * lead a line; three days after the last, with their brand and SMS eager-loaded: three in all), however many
 * lines; then each line looks only at the transactions of about its amount, in memory.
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

    // An SMS'd transaction may still lead the line by this many days: a statement never dates a purchase before its SMS
    public const SMS_NEAR_DAYS = 7;

    /**
     * $accountId is the statement's account: only its transactions and those on no account are read. Without one,
     * every transaction is.
     *
     * @param  array<int, array{day: string, amount: float, brand_ids: array<int, int>, direction?: ?string, transfer?: bool, transfer_account_id?: ?int, untracked?: bool}>  $lines  by index; day is YYYY-MM-DD; direction out or in when the statement says; transfer for a line moving money to or from another of the owner's accounts, with transfer_account_id the other account it resolved to (B2) and untracked whether it said so instead
     * @return array<int, array{status: string, transaction: ?Transaction, candidates: array<int, Transaction>}> by the same index
     */
    public function match(array $lines, ?int $accountId = null): array
    {
        if ($lines === []) {
            return [];
        }

        $lineDays = array_map(fn (array $line) => self::dayNumber($line['day']), $lines);
        $transactions = $this->transactionsAround(min($lineDays), max($lineDays), $accountId);

        // By amount in cents, so each line looks only at the transactions of about its amount
        $byCents = [];
        $order = [];
        $dayOf = [];
        $legIds = [];
        foreach ($transactions as $position => $transaction) {
            // By size, not sign: a refund is stored negative (B8), but a statement line is always positive
            $byCents[self::cents(abs($transaction->amount))][] = $transaction;
            $order[$transaction->id] = $position;
            $dayOf[$transaction->id] = self::dayNumber($transaction->created_at->format('Y-m-d'));

            if ($transaction->isLeg()) {
                $legIds[] = $transaction->id;
            }
        }

        // Each leg's transfer state, one query, only when the window holds one (B2)
        $transferStates = self::transferStates($legIds);

        // Every transaction that may be each line (near), and how good each clean match would be (tiers): 0 the
        // same day at a brand the line names, 1 the same day from an SMS at another brand, 2 and 3 the same a day apart
        $near = [];
        $tiers = [];
        foreach ($lines as $index => $line) {
            $brandIds = array_flip(array_map('intval', $line['brand_ids']));
            $cents = self::cents($line['amount']);
            $direction = $line['direction'] ?? null;
            $isTransfer = (bool) ($line['transfer'] ?? false);
            $transferAccountId = $line['transfer_account_id'] ?? null;
            $untracked = (bool) ($line['untracked'] ?? false);

            for ($bucket = $cents - 2; $bucket <= $cents + 2; $bucket++) {
                foreach ($byCents[$bucket] ?? [] as $transaction) {
                    // Same reason: compare sizes, so a refund of the line's amount is found instead of missed as "new"
                    if (abs(abs($transaction->amount) - $line['amount']) > self::AMOUNT_TOLERANCE + 0.000001) {
                        continue;
                    }

                    // Positive: the transaction is before the line
                    $lead = $lineDays[$index] - $dayOf[$transaction->id];
                    $days = abs($lead);
                    // An SMS'd transaction may lead by up to SMS_NEAR_DAYS; it's still never a clean match that far out
                    $leadsBySms = $transaction->sms !== null && $lead > self::NEAR_DAYS && $lead <= self::SMS_NEAR_DAYS;

                    if ($days > self::NEAR_DAYS && ! $leadsBySms) {
                        continue;
                    }

                    $near[$index][$transaction->id] = $transaction;

                    if ($days > self::NEAR_DAYS) {
                        continue;
                    }

                    // Money the other way from what the line says may still be it, but never for sure
                    $sameWay = $direction === null || ($direction === Transaction::IN) === $transaction->movesIn();
                    // A leg is to a transfer line what the same brand is to a purchase, but only the leg it could
                    // really be (B2): never another transfer's leg of the same amount and day
                    $sameBrand = ($transaction->brand_id !== null && isset($brandIds[(int) $transaction->brand_id]))
                        || ($isTransfer && $transaction->isLeg() && self::legFitsTransfer($transaction->id, $transferAccountId, $untracked, $transferStates));
                    // An SMS at another brand is a clean match only when the line itself names no brand; a transfer
                    // line names no brand either, but it's never matched to a standard SMS'd transaction this way
                    $smsMatch = $transaction->sms !== null && $brandIds === [] && ! $isTransfer;

                    if ($days <= self::MATCH_DAYS && $sameWay && ($sameBrand || $smsMatch)) {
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

            if ($candidates === []) {
                // Every nearby transaction is taken: before calling the line new, see whether a chain of other lines
                // giving theirs up would reach one nobody took
                $visited = [];

                if ($free = $this->freeTransaction($index, $near, $taken, $visited)) {
                    $candidates = [$free];
                }
            }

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
     * Whether a chain of lines giving up what they took, each taking one of its own other near transactions
     * instead, would reach a transaction nobody took: $index's own near transactions first, then, for each
     * that's taken, the near transactions of the line that took it, and so on. A simple Kuhn-style search: each
     * line is visited at most once, so a chain that loops back on itself is given up on rather than walked
     * forever. The chain is never actually applied: a line this reaches is unclear, not matched.
     *
     * @param  array<int, array<int, Transaction>>  $near  line index => transaction id => transaction
     * @param  array<int, int>  $taken  transaction id => the line index that took it
     * @param  array<int, true>  $visited  line index => visited so far, by reference
     */
    private function freeTransaction(int $index, array $near, array $taken, array &$visited): ?Transaction
    {
        if (isset($visited[$index])) {
            return null;
        }

        $visited[$index] = true;

        foreach ($near[$index] ?? [] as $id => $transaction) {
            if (! isset($taken[$id])) {
                return $transaction;
            }
        }

        foreach (array_keys($near[$index] ?? []) as $id) {
            if ($free = $this->freeTransaction($taken[$id], $near, $taken, $visited)) {
                return $free;
            }
        }

        return null;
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
     * Each leg's transfer state, by id, from one query (skipped when there are none, so plain purchases never pay
     * for it): "waiting" (no transfers row references it at all, so nobody's claimed it); "one_sided" (a transfers
     * row with its other side empty, a deliberate transfer to or from an account the owner doesn't track); or
     * "linked", with other_account_id the other leg's account (itself possibly still null). Left out of the
     * result for "waiting", like legsKeptOff()'s leg not kept off: legFitsTransfer() reads that as waiting.
     *
     * @param  array<int, int>  $legIds
     * @return array<int, array{state: string, other_account_id: ?int}>
     */
    private static function transferStates(array $legIds): array
    {
        if ($legIds === []) {
            return [];
        }

        $states = [];

        DB::table('transfers')
            ->leftJoin('transactions as o', 'o.id', '=', 'transfers.out_transaction_id')
            ->leftJoin('transactions as i', 'i.id', '=', 'transfers.in_transaction_id')
            ->where(fn ($query) => $query->whereIn('transfers.out_transaction_id', $legIds)->orWhereIn('transfers.in_transaction_id', $legIds))
            ->get(['transfers.out_transaction_id', 'transfers.in_transaction_id', 'o.account_id as out_account_id', 'i.account_id as in_account_id'])
            ->each(function ($row) use (&$states, $legIds) {
                $outId = $row->out_transaction_id !== null ? (int) $row->out_transaction_id : null;
                $inId = $row->in_transaction_id !== null ? (int) $row->in_transaction_id : null;

                if ($outId !== null && in_array($outId, $legIds, true)) {
                    $states[$outId] = $inId === null
                        ? ['state' => 'one_sided', 'other_account_id' => null]
                        : ['state' => 'linked', 'other_account_id' => $row->in_account_id !== null ? (int) $row->in_account_id : null];
                }

                if ($inId !== null && in_array($inId, $legIds, true)) {
                    $states[$inId] = $outId === null
                        ? ['state' => 'one_sided', 'other_account_id' => null]
                        : ['state' => 'linked', 'other_account_id' => $row->out_account_id !== null ? (int) $row->out_account_id : null];
                }
            });

        return $states;
    }

    /**
     * Whether a transfer line may cleanly claim $legId (B2), by its transfer state: still waiting (nobody's
     * claimed it yet, whatever the line names); linked, with the other side on $transferAccountId or still on no
     * account (too soon to rule out); or one-sided, only when the line itself says $untracked. A line whose own
     * account didn't resolve ($transferAccountId null, $untracked false) matches only a leg still waiting.
     *
     * @param  array<int, array{state: string, other_account_id: ?int}>  $states
     */
    private static function legFitsTransfer(int $legId, ?int $transferAccountId, bool $untracked, array $states): bool
    {
        $state = $states[$legId] ?? ['state' => 'waiting', 'other_account_id' => null];

        return match ($state['state']) {
            'waiting' => true,
            'one_sided' => $untracked,
            'linked' => $transferAccountId !== null && ($state['other_account_id'] === null || $state['other_account_id'] === $transferAccountId),
        };
    }

    /**
     * Every transaction from a week before the first day (far enough back for an SMS'd one that leads a line) to
     * three days after the last, oldest first: on $accountId or on none, when it's given.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Transaction>
     */
    private function transactionsAround(int $firstDay, int $lastDay, ?int $accountId)
    {
        return Transaction::query()
            ->with(['brand', 'sms:id,transaction_id'])
            ->when($accountId !== null, fn ($query) => $query->where(fn ($query) => $query->whereNull('account_id')->orWhere('account_id', $accountId)))
            ->where('created_at', '>=', self::day($firstDay - self::SMS_NEAR_DAYS)->startOfDay())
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
