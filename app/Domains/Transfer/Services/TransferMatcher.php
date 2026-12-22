<?php

namespace App\Domains\Transfer\Services;

use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Finds a transfer's other side.
 *
 * - autoLink(): a new leg is linked to the one waiting leg of the other direction with the same amount on
 *   another account, the out at most 4 days before the in (by day). Several candidates leave it waiting.
 * - suggestions(): Needs you's "Looks like a transfer": money out on one account and in on another, the same
 *   amount, within 4 days, from the last 60 days, never a pair dismissed before, at most one of them already a
 *   leg and neither on a transfer; taken one to one, the closest days first.
 * - waitingLegs(): legs still waiting more than 4 days after their day, for "Where did it go?".
 *
 * Both pair accounts in one currency only: across two the amounts differ, so such a transfer is linked by hand (or
 * by an SMS that names the other account).
 */
class TransferMatcher
{
    // The other side of a transfer lands within this many days
    public const DAYS = 4;

    // How far back suggestions look, so old history doesn't flood Needs you
    public const SUGGEST_DAYS = 60;

    // Needs you lists this many of each
    public const NEEDS_YOU = 10;

    // Legs are stored positive; an amount this close is the same amount
    private const SAME_AMOUNT = 0.0005;

    public function __construct(
        private readonly ExchangeRates $rates
    ) {}

    /**
     * Links $leg to the one waiting leg that fits it, if exactly one does. Returns the transfer made, if any.
     */
    public function autoLink(Transaction $leg): ?Transfer
    {
        if (! $leg->isLeg() || $leg->account_id === null || $this->isOnTransfer($leg)) {
            return null;
        }

        $candidates = $this->waitingCounterparts($leg, true)->limit(2)->get();

        return $candidates->count() === 1 ? $this->tryLink($leg, $candidates->first()) : null;
    }

    /**
     * The waiting leg on $accountId that fits $leg best (the closest moment, then the oldest): the other
     * direction, the same amount, within 4 days (after an out, before an in when $inOrder, either way otherwise).
     */
    public function closestWaiting(Transaction $leg, int $accountId, bool $inOrder): ?Transaction
    {
        $moment = $leg->created_at->getTimestamp();

        return $this->waitingCounterparts($leg, $inOrder, $accountId)
            ->get()
            ->sortBy(fn (Transaction $candidate) => [abs($candidate->created_at->getTimestamp() - $moment), $candidate->id])
            ->first();
    }

    /**
     * Links two legs, unless one was linked by something else in the meantime (the unique keys refuse it): then
     * nothing changes and null comes back. In a savepoint, so the caller's transaction carries on.
     */
    public function tryLink(Transaction $one, Transaction $other): ?Transfer
    {
        [$out, $in] = $one->direction === Transaction::OUT ? [$one, $other] : [$other, $one];

        try {
            return DB::transaction(fn () => Transfer::query()->create([
                'out_transaction_id' => $out->id,
                'in_transaction_id' => $in->id,
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Pairs that look like a transfer: how many there are, and the newest $limit with their transactions (each
     * with its brand, account and transfer loaded). The candidates come from one query, however many
     * transactions there are; the listed ones are read with a few more.
     *
     * @return array{count: int, items: array<int, array{out: Transaction, in: Transaction}>}
     */
    public function suggestions(int $limit = self::NEEDS_YOU): array
    {
        $since = Carbon::today()->subDays(self::SUGGEST_DAYS)->format('Y-m-d H:i:s');

        $candidates = DB::table('transactions as o')
            ->join('transactions as i', function (JoinClause $join) {
                $join->on(DB::raw('ABS(i.amount)'), '=', DB::raw('ABS(o.amount)'))
                    ->on('i.account_id', '<>', 'o.account_id');
            })
            // One currency: the same figure in two currencies isn't the same money
            ->join('accounts as oa', 'oa.id', '=', 'o.account_id')
            ->join('accounts as ia', function (JoinClause $join) {
                $join->on('ia.id', '=', 'i.account_id')->on('ia.currency', '=', 'oa.currency');
            })
            ->whereNotNull('o.account_id')
            ->whereNotNull('i.account_id')
            ->where('o.created_at', '>=', $since)
            ->where('i.created_at', '>=', $since)
            ->where('o.amount', '<>', 0)
            ->whereRaw(self::movesOut('o'))
            ->whereRaw(self::movesIn('i'))
            // At most one of them already a leg
            ->where(fn (QueryBuilder $query) => $query->where('o.kind', Transaction::STANDARD)->orWhere('i.kind', Transaction::STANDARD))
            ->whereNotExists(fn (QueryBuilder $query) => self::onTransfer($query, 'out_transaction_id', 'o.id'))
            ->whereNotExists(fn (QueryBuilder $query) => self::onTransfer($query, 'in_transaction_id', 'o.id'))
            ->whereNotExists(fn (QueryBuilder $query) => self::onTransfer($query, 'out_transaction_id', 'i.id'))
            ->whereNotExists(fn (QueryBuilder $query) => self::onTransfer($query, 'in_transaction_id', 'i.id'))
            ->whereNotExists(fn (QueryBuilder $query) => $query->selectRaw('1')
                ->from('transfer_dismissals as d')
                ->whereColumn('d.out_transaction_id', 'o.id')
                ->whereColumn('d.in_transaction_id', 'i.id'))
            ->select('o.id as out_id', 'i.id as in_id', 'o.created_at as out_at', 'i.created_at as in_at')
            ->get()
            ->map(fn ($row) => [
                'out' => (int) $row->out_id,
                'in' => (int) $row->in_id,
                'out_at' => (string) $row->out_at,
                'in_at' => (string) $row->in_at,
                'apart' => abs(strtotime((string) $row->in_at) - strtotime((string) $row->out_at)),
            ])
            ->filter(fn (array $pair) => abs(self::dayNumber($pair['in_at']) - self::dayNumber($pair['out_at'])) <= self::DAYS)
            ->sortBy([['apart', 'asc'], ['out', 'asc'], ['in', 'asc']]);

        // One to one, the closest first
        $used = [];
        $pairs = [];
        foreach ($candidates as $pair) {
            if (isset($used[$pair['out']]) || isset($used[$pair['in']])) {
                continue;
            }

            $used[$pair['out']] = $used[$pair['in']] = true;
            $pairs[] = $pair;
        }

        $listed = collect($pairs)
            ->sortBy([['out_at', 'desc'], ['out', 'desc']])
            ->take($limit)
            ->values();

        if ($listed->isEmpty()) {
            return ['count' => count($pairs), 'items' => []];
        }

        $transactions = Transaction::query()
            ->with(['brand.category', 'account'])
            ->whereIn('id', $listed->flatMap(fn (array $pair) => [$pair['out'], $pair['in']])->all())
            ->get();
        Transaction::loadTransfers($transactions);
        $transactions = $transactions->keyBy('id');

        return [
            'count' => count($pairs),
            'items' => $listed
                ->filter(fn (array $pair) => $transactions->has($pair['out']) && $transactions->has($pair['in']))
                ->map(fn (array $pair) => ['out' => $transactions[$pair['out']], 'in' => $transactions[$pair['in']]])
                ->values()
                ->all(),
        ];
    }

    /**
     * Legs still waiting for their other side more than 4 days after their day, newest first: how many, and the
     * first $limit (with their accounts and transfers loaded).
     *
     * @return array{count: int, items: EloquentCollection<int, Transaction>}
     */
    public function waitingLegs(int $limit = self::NEEDS_YOU): array
    {
        $query = $this->waiting(Transaction::query())
            ->where('created_at', '<', Carbon::today()->subDays(self::DAYS)->startOfDay());

        $items = (clone $query)
            ->with(['brand.category', 'account'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
        Transaction::loadTransfers($items);

        return [
            'count' => $items->count() < $limit ? $items->count() : (clone $query)->count(),
            'items' => $items,
        ];
    }

    /**
     * Legs with no transfer yet.
     */
    public function waiting(Builder $transactions): Builder
    {
        return $transactions
            ->where('transactions.kind', Transaction::TRANSFER)
            ->whereDoesntHave('transferAsOut')
            ->whereDoesntHave('transferAsIn');
    }

    public function isOnTransfer(Transaction $transaction): bool
    {
        return Transfer::query()
            ->where('out_transaction_id', $transaction->id)
            ->orWhere('in_transaction_id', $transaction->id)
            ->exists();
    }

    /**
     * Waiting legs that could be $leg's other side: the other direction, the same amount, on another account
     * ($accountId when given), within 4 days of its day (after an out, before an in, when $inOrder), and never
     * dismissed as a pair with it.
     */
    private function waitingCounterparts(Transaction $leg, bool $inOrder, ?int $accountId = null): Builder
    {
        $isOut = $leg->direction === Transaction::OUT;
        $day = $leg->created_at->copy()->startOfDay();

        // By day, so an SMS dated without a time (00:00) still pairs with one timed later the same day
        [$from, $to] = match (true) {
            ! $inOrder => [$day->copy()->subDays(self::DAYS), $day->copy()->addDays(self::DAYS)->endOfDay()],
            $isOut => [$day->copy(), $day->copy()->addDays(self::DAYS)->endOfDay()],
            default => [$day->copy()->subDays(self::DAYS), $day->copy()->endOfDay()],
        };

        return $this->waiting(Transaction::query())
            ->whereKeyNot($leg->id)
            ->where('direction', $isOut ? Transaction::IN : Transaction::OUT)
            ->whereBetween('amount', [abs($leg->amount) - self::SAME_AMOUNT, abs($leg->amount) + self::SAME_AMOUNT])
            ->whereNotNull('account_id')
            // On an account in the leg's own currency
            ->whereIn('account_id', DB::table('accounts')->select('id')->where('currency', $this->rates->currencyOf($leg->account_id === null ? null : (int) $leg->account_id)))
            ->when($leg->account_id !== null, fn (Builder $query) => $query->where('account_id', '<>', $leg->account_id))
            ->when($accountId !== null, fn (Builder $query) => $query->where('account_id', $accountId))
            ->whereBetween('created_at', [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')])
            ->whereNotExists(fn (QueryBuilder $query) => $query->selectRaw('1')
                ->from('transfer_dismissals as d')
                ->where('d.' . ($isOut ? 'out_transaction_id' : 'in_transaction_id'), $leg->id)
                ->whereColumn('d.' . ($isOut ? 'in_transaction_id' : 'out_transaction_id'), 'transactions.id'));
    }

    private static function onTransfer(QueryBuilder $query, string $side, string $column): QueryBuilder
    {
        return $query->selectRaw('1')->from('transfers')->whereColumn("transfers.{$side}", $column);
    }

    // Money really leaving an account: a refund stored negative moved the other way (Transaction::movesIn())
    private static function movesOut(string $table): string
    {
        return "(({$table}.direction = 'out' and {$table}.amount >= 0) or ({$table}.direction = 'in' and {$table}.amount < 0))";
    }

    private static function movesIn(string $table): string
    {
        return "(({$table}.direction = 'in' and {$table}.amount >= 0) or ({$table}.direction = 'out' and {$table}.amount < 0))";
    }

    // A day as a whole number, so days apart is a subtraction
    private static function dayNumber(string $moment): int
    {
        return intdiv((int) strtotime(substr($moment, 0, 10) . ' 00:00:00 UTC'), 86400);
    }
}
