<?php

namespace App\Domains\Transaction\Services;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one place money is added up, so Home, Insights, budgets and the kiosk can't disagree.
 *
 * - Spending is EXPENSES only. SAVINGS and INVESTMENT are neither spending nor income.
 * - Net worth is income − expenses; cash also takes out savings and investment.
 * - A transaction's type comes from its brand's category, so a brand without a category counts in no type's total.
 * - Ranges are [from, to] with both ends included, applied to `transactions.created_at` as given:
 *   callers decide whether `to` is a moment, the end of a day, or a bare date.
 * - Once an account counts (open, not left out of totals), net worth, cash, savings and investments are the
 *   accounts' balances instead (see ACCOUNT_BALANCES); with none counted, they stay the category formulas above.
 *
 * Everything is summed in SQL.
 *
 * Balances: an account's balance at a moment is the latest balance check at or before it plus the money in and
 * less the money out since; with no check before it, the earliest check after it less what came in between; with
 * no check at all, everything from 0. A transaction sits at (created_at, id); a check tied to a transaction right
 * after it; a typed check at its moment, after every transaction at or before it. Balances are asset-style:
 * a debt (card, loan) is negative here, and Account::shown() flips it to what's owed.
 */
class Ledger
{
    public const DAY = 'day';
    public const MONTH = 'month';

    /**
     * What each balance adds and takes away, by category type: net worth is income less spending (money saved or
     * invested is still yours), cash is also less what went to savings and investment. netWorth() and cash() add up the same.
     */
    public const BALANCES = [
        'net_worth' => [Category::INCOME => 1, Category::EXPENSES => -1],
        'cash' => [Category::INCOME => 1, Category::EXPENSES => -1, Category::SAVINGS => -1, Category::INVESTMENT => -1],
        'savings' => [Category::SAVINGS => 1],
        'investment' => [Category::INVESTMENT => 1],
    ];

    /**
     * The accounts each balance adds up once accounts exist, by kind (every kind for net worth). Only accounts not
     * left out of totals, and not closed by then, count.
     */
    public const ACCOUNT_BALANCES = [
        'net_worth' => null,
        'cash' => [Account::CURRENT, Account::CASH],
        'savings' => [Account::SAVINGS],
        'investment' => [Account::INVESTMENT],
    ];

    // What a transaction adds to its account's balance: the amount in, or less the amount out
    public const FLOW = "CASE WHEN transactions.direction = 'in' THEN transactions.amount ELSE -transactions.amount END";

    // A check's place: a tied check right after its transaction, a typed one after everything at its moment
    private const CHECK_TIME = 'COALESCE(ct.created_at, c.at)';
    private const CHECK_ID = 'COALESCE(ct.id, 9223372036854775807)';

    // The id of a place after every transaction at its moment
    private const LAST = PHP_INT_MAX;

    private const TYPE_SCOPES = [
        Category::EXPENSES => 'expenses',
        Category::INCOME => 'income',
        Category::SAVINGS => 'savings',
        Category::INVESTMENT => 'investment',
    ];

    /**
     * Transactions of one category type (Category::EXPENSES, INCOME, SAVINGS or INVESTMENT).
     */
    public function ofType(string $type): Builder
    {
        return Transaction::query()->{self::TYPE_SCOPES[$type]}();
    }

    /**
     * One brand's transactions, whether or not the brand has a category.
     */
    public function ofBrand(int $brandId): Builder
    {
        return Transaction::query()->where('transactions.brand_id', $brandId);
    }

    /**
     * Transactions whose brand is in one of the categories (ids, or a query selecting them), whatever their type.
     */
    public function inCategories($categoryIds): Builder
    {
        return Transaction::query()->whereHas('brand', fn (Builder $query) => $query->whereIn('category_id', $categoryIds));
    }

    /**
     * Transactions in a budget period: $start <= created_at < $end, so one at 00:00 on the day the next
     * period starts (every SMS without a time) counts in that next period only.
     */
    public function inPeriod(Builder $transactions, Carbon $start, Carbon $end): Builder
    {
        return $transactions->where('transactions.created_at', '>=', $start)->where('transactions.created_at', '<', $end);
    }

    /**
     * The total of one category type, all time or within [from, to].
     */
    public function total(string $type, ?array $range = null): float
    {
        return $this->sum($this->within($this->ofType($type), $range));
    }

    public function spending(?array $range = null): float
    {
        return $this->total(Category::EXPENSES, $range);
    }

    /**
     * Income − expenses up to and including $at (all time without it): what there is now.
     * Once an account exists: what the counted accounts hold, less what's owed on them.
     */
    public function netWorth(?Carbon $at = null): float
    {
        if ($this->hasAccounts()) {
            return $this->accountTotal('net_worth', $at);
        }

        $upTo = fn (Builder $query) => $at ? $query->where('created_at', '<=', $at) : $query;

        return $this->sum($upTo($this->ofType(Category::INCOME))) - $this->sum($upTo($this->ofType(Category::EXPENSES)));
    }

    /**
     * Income − expenses within [from, to]: how much the range added to net worth, or took away.
     */
    public function netChange(array $range): float
    {
        if ($this->hasAccounts()) {
            return round($this->netWorth($range[1]) - $this->netWorth(Carbon::parse($range[0])->subSecond()), 3);
        }

        return $this->total(Category::INCOME, $range) - $this->total(Category::EXPENSES, $range);
    }

    /**
     * All time: income − expenses − savings − investment, what's left as cash.
     */
    public function cash(): float
    {
        if ($this->hasAccounts()) {
            return $this->accountTotal('cash');
        }

        return $this->total(Category::INCOME)
            - ($this->total(Category::EXPENSES) + $this->total(Category::INVESTMENT) + $this->total(Category::SAVINGS));
    }

    /**
     * The total of any set of transactions.
     */
    public function sum(Builder $transactions): float
    {
        return (float) $transactions->sum('transactions.amount');
    }

    /**
     * Totals per day (Y-m-d) or month (Y-m), oldest first. Periods with nothing are left out.
     *
     * @return Collection<string, float>
     */
    public function totalsByPeriod(Builder $transactions, string $period): Collection
    {
        $key = $period === self::DAY ? 'DATE(transactions.created_at)' : self::dateFormat('%Y-%m', 'transactions.created_at');

        return $transactions
            ->selectRaw("{$key} as period, SUM(transactions.amount) as total")
            ->groupBy('period')
            ->orderBy('period')
            ->pluck('total', 'period')
            ->map(fn ($total) => (float) $total);
    }

    /**
     * Running total per day from $from to $to, one entry per day, rounded to cents.
     * $transactions narrows it (to a category, a brand, or income); spending without it.
     */
    public function runningDaily(Carbon $from, Carbon $to, ?Builder $transactions = null): array
    {
        $totals = $this->totalsByPeriod(
            ($transactions ?? $this->ofType(Category::EXPENSES))->whereBetween('created_at', [$from, $to]),
            self::DAY
        );

        $running = 0;
        $series = [];
        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
            $running += $totals[$day->format('Y-m-d')] ?? 0;
            $series[] = round($running, 2);
        }

        return $series;
    }

    /**
     * Per-brand totals (brand_id, total, count), biggest first. Add limits, havings or eager loads as needed.
     */
    public function byBrand(Builder $transactions): Builder
    {
        return $transactions
            ->selectRaw('transactions.brand_id, SUM(transactions.amount) as total, COUNT(*) as count')
            ->groupBy('transactions.brand_id')
            ->orderByDesc('total');
    }

    /**
     * Per-category totals of one type, biggest first, with what's needed to draw each category.
     *
     * @return Collection<int, array{id: int, name: string, color: ?string, icon: ?string, total: float, count: int}>
     */
    public function byCategory(string $type, ?array $range = null): Collection
    {
        $query = Transaction::query()
            ->join('brands', 'brands.id', '=', 'transactions.brand_id')
            ->join('categories', 'categories.id', '=', 'brands.category_id')
            ->where('categories.type', $type)
            ->groupBy('categories.id', 'categories.name', 'categories.color', 'categories.icon')
            ->selectRaw('categories.id, categories.name, categories.color, categories.icon, SUM(transactions.amount) as total, COUNT(*) as count')
            ->orderByDesc('total');

        return $this->within($query, $range)
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'name' => $row->name,
                'color' => $row->color,
                'icon' => $row->icon,
                'total' => (float) $row->total,
                'count' => (int) $row->count,
            ]);
    }

    /**
     * All-time totals per category, whatever the category's type: what each holds now.
     *
     * @return Collection<int, float> category id => total
     */
    public function totalsByCategory(array $categoryIds): Collection
    {
        if ($categoryIds === []) {
            return collect();
        }

        return Transaction::query()
            ->join('brands', 'brands.id', '=', 'transactions.brand_id')
            ->whereIn('brands.category_id', $categoryIds)
            ->selectRaw('brands.category_id, SUM(transactions.amount) as total')
            ->groupBy('brands.category_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->category_id => (float) $row->total]);
    }

    /**
     * Totals per category per day for transactions with $from <= created_at < $to, whatever the category's type.
     *
     * @return Collection<int, Collection<string, float>> category id => [Y-m-d => total]
     */
    public function dailyByCategory(array $categoryIds, Carbon $from, Carbon $to): Collection
    {
        return Transaction::query()
            ->join('brands', 'brands.id', '=', 'transactions.brand_id')
            ->whereIn('brands.category_id', $categoryIds)
            ->where('transactions.created_at', '>=', $from)
            ->where('transactions.created_at', '<', $to)
            ->selectRaw('brands.category_id, DATE(transactions.created_at) as day, SUM(transactions.amount) as total')
            ->groupBy('brands.category_id', 'day')
            ->toBase()
            ->get()
            ->groupBy('category_id')
            ->map(fn (Collection $rows) => $rows->mapWithKeys(fn ($row) => [$row->day => (float) $row->total]));
    }

    /**
     * One account's transactions.
     */
    public function ofAccount(int $accountId): Builder
    {
        return Transaction::query()->where('transactions.account_id', $accountId);
    }

    // Net worth and the other balances come from the accounts once one counts toward them (open, not left out of
    // totals); with none, or only excluded or closed ones, they stay the category formulas.
    public function hasAccounts(): bool
    {
        return Account::query()->counted()->exists();
    }

    /**
     * Every account's balance at $at, asset-style; now (everything recorded) without it.
     *
     * @return Collection<int, float> account id => balance
     */
    public function balances(?Carbon $at = null): Collection
    {
        return $this->withBalances(null, $at)->mapWithKeys(fn (Account $account) => [$account->id => $account->balance()]);
    }

    /**
     * The accounts $accounts selects (every account without it), each with its balance at $at set
     * (Account::balance(), shown()), in three queries however many accounts there are: the accounts with the
     * check each one starts from, those checks, and the flows since.
     *
     * @return EloquentCollection<int, Account>
     */
    public function withBalances(?Builder $accounts = null, ?Carbon $at = null): EloquentCollection
    {
        return $this->balancesAt($accounts ?? Account::query(), $at === null ? null : [self::stamp($at), self::LAST]);
    }

    /**
     * One account's balance right after the transaction at ($time, $id), its tied check included; with no id,
     * after everything at $time. The running balance on an account's page starts from here.
     */
    public function balanceAt(Account $account, Carbon|string $time, ?int $id = null): float
    {
        $time = $time instanceof Carbon ? self::stamp($time) : $time;

        return $this->balancesAt(Account::query()->whereKey($account->id), [$time, $id ?? self::LAST])->first()?->balance() ?? 0.0;
    }

    /**
     * Each account's balance at the end of each of $days ('Y-m-d', oldest first), with null standing for now
     * (everything recorded, always last). Two queries however many accounts and days: the checks, and the flows
     * per account per day; and a third for the transactions on days where a check sits in the middle of the day.
     *
     * @param  iterable<int, Account>  $accounts
     * @param  array<int, ?string>  $days
     * @return array<int, array<int, float>> account id => a balance per day, asset-style
     */
    public function series(iterable $accounts, array $days): array
    {
        $accounts = collect($accounts)->keyBy('id');

        if ($accounts->isEmpty()) {
            return [];
        }

        $ids = $accounts->keys()->all();
        $checks = $this->checkPlaces()->whereIn('c.account_id', $ids)->get()
            ->map(fn ($row) => self::place($row))
            ->sort(fn ($a, $b) => [$a->time, $a->id, $a->check] <=> [$b->time, $b->id, $b->check])
            ->groupBy('account');

        $daily = DB::table('transactions')
            ->whereIn('transactions.account_id', $ids)
            ->selectRaw('transactions.account_id, DATE(transactions.created_at) as day, SUM(' . self::FLOW . ') as total')
            ->groupBy('transactions.account_id', 'day')
            ->get()
            ->groupBy('account_id')
            ->map(fn (Collection $rows) => $rows->mapWithKeys(fn ($row) => [(string) $row->day => (float) $row->total])->sortKeys()->all());

        $intraDay = $this->intraDay($checks);
        $series = [];

        foreach ($accounts as $id => $account) {
            $flows = new DailyFlows($daily[$id] ?? [], $intraDay[$id] ?? []);
            $accountChecks = ($checks[$id] ?? collect())->values()->all();
            $next = 0;
            $values = [];

            foreach ($days as $day) {
                // The latest check at or before the end of the day, else the earliest after it
                $end = $day === null ? null : $day . ' 23:59:59';

                while ($next < count($accountChecks) && ($end === null || $accountChecks[$next]->time <= $end)) {
                    $next++;
                }

                $anchor = $accountChecks[$next - 1] ?? $accountChecks[0] ?? null;
                $atDay = $day === null ? $flows->total() : $flows->untilEndOf($day);

                $values[] = self::money($anchor === null
                    ? $atDay
                    : $account->fromShown($anchor->balance) + $atDay - $flows->until($anchor->time, $anchor->id));
            }

            $series[$id] = $values;
        }

        return $series;
    }

    /**
     * An account's checks that sit after the transaction at $after (one tied to it included) and before the
     * transaction at $before ([time, id] each, either end open with null), in the order they sit, each with its
     * place (place_time, and place_id: the transaction it sits after, or PHP_INT_MAX for a typed check).
     *
     * @param  ?array{0: string, 1: int}  $after
     * @param  ?array{0: string, 1: int}  $before
     * @return EloquentCollection<int, BalanceCheck>
     */
    public function checksBetween(int $accountId, ?array $after, ?array $before): EloquentCollection
    {
        return $this->checksOf($accountId)
            ->when($after !== null, fn (Builder $query) => $query->whereRaw(
                '(' . self::CHECK_TIME . ' > ? or (' . self::CHECK_TIME . ' = ? and ' . self::CHECK_ID . ' >= ?))',
                [$after[0], $after[0], $after[1]]
            ))
            ->when($before !== null, fn (Builder $query) => $query->whereRaw(
                '(' . self::CHECK_TIME . ' < ? or (' . self::CHECK_TIME . ' = ? and ' . self::CHECK_ID . ' < ?))',
                [$before[0], $before[0], $before[1]]
            ))
            ->orderByRaw(self::CHECK_TIME . ', ' . self::CHECK_ID . ', c.id')
            ->get();
    }

    /**
     * The check an account's balance now starts from: the one that sits last.
     */
    public function latestCheck(int $accountId): ?BalanceCheck
    {
        return $this->checksOf($accountId)
            ->orderByRaw(self::CHECK_TIME . ' desc, ' . self::CHECK_ID . ' desc, c.id desc')
            ->first();
    }

    /**
     * What a transaction adds to its account's balance, as FLOW does in SQL.
     */
    public static function flowOf(Transaction $transaction): float
    {
        return $transaction->direction === Transaction::IN ? $transaction->amount : -$transaction->amount;
    }

    /**
     * The first day any of the accounts has a transaction or a check, or null when they have neither.
     *
     * @param  array<int, int>  $accountIds
     */
    public function firstDay(array $accountIds): ?string
    {
        if ($accountIds === []) {
            return null;
        }

        $transaction = DB::table('transactions')->whereIn('account_id', $accountIds)->min('created_at');
        $check = DB::table('balance_checks as c')
            ->leftJoin('transactions as ct', 'ct.id', '=', 'c.transaction_id')
            ->whereIn('c.account_id', $accountIds)
            ->min(DB::raw(self::CHECK_TIME));

        $first = collect([$transaction, $check])->filter()->map(fn ($time) => substr((string) $time, 0, 10))->min();

        return $first ?: null;
    }

    /**
     * A balance (net_worth, cash, savings or investment) from the accounts at $at, now without it: the counted
     * accounts of its kinds. A moment from the end of today on is now, with everything recorded, as on the accounts' pages.
     */
    public function accountTotal(string $balance, ?Carbon $at = null): float
    {
        $at = $at === null || $at->gte(now()->endOfDay()) ? null : $at;

        return self::money($this->withBalances($this->accountsFor($balance)->counted($at), $at)->sum(fn (Account $account) => $account->balance()));
    }

    /**
     * The same balance at the end of each of $days (null for now, last), an account counting only while it's
     * counted: not left out of totals, and not closed on or before the day.
     *
     * @param  array<int, ?string>  $days
     * @return array<int, float> a total per day
     */
    public function accountTotals(string $balance, array $days): array
    {
        $accounts = $this->accountsFor($balance)->where('exclude_from_totals', false)->get();
        $series = $this->series($accounts, $days);

        return array_map(function (?string $day, int $i) use ($accounts, $series) {
            $total = 0.0;

            foreach ($accounts as $account) {
                $closedOn = $account->closed_on?->toDateString();

                if ($closedOn === null || ($day !== null && $closedOn > $day)) {
                    $total += $series[$account->id][$i];
                }
            }

            return self::money($total);
        }, $days, array_keys($days));
    }

    /**
     * The first day the accounts a balance adds up have a transaction or a check.
     */
    public function firstAccountDay(string $balance): ?string
    {
        return $this->firstDay($this->accountsFor($balance)->where('exclude_from_totals', false)->pluck('id')->all());
    }

    /**
     * A date column formatted the same way on MySQL and SQLite, e.g. '%Y-%m' for the month.
     */
    public static function dateFormat(string $format, string $column = 'created_at'): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return "strftime('{$format}', {$column})";
        }

        return "date_format({$column}, '{$format}')";
    }

    private function within(Builder $query, ?array $range): Builder
    {
        return $range ? $query->whereBetween('transactions.created_at', $range) : $query;
    }

    // The accounts a balance (net_worth, cash, savings, investment) adds up
    private function accountsFor(string $balance): Builder
    {
        $kinds = self::ACCOUNT_BALANCES[$balance] ?? null;

        return Account::query()->when($kinds !== null, fn (Builder $query) => $query->whereIn('kind', $kinds));
    }

    /**
     * Balances at a place ([time, id]: after every transaction at or before it), or now with null.
     *
     * @param  ?array{0: string, 1: int}  $place
     * @return EloquentCollection<int, Account>
     */
    private function balancesAt(Builder $accounts, ?array $place): EloquentCollection
    {
        $accounts = $accounts
            ->select('accounts.*')
            ->addSelect(['before_check_id' => $this->anchor($place, true)])
            ->when($place !== null, fn (Builder $query) => $query->addSelect(['after_check_id' => $this->anchor($place, false)]))
            ->get();

        $anchorIds = $accounts->map(fn (Account $account) => $account->before_check_id ?? $account->after_check_id)->filter()->values()->all();
        $anchors = $anchorIds === []
            ? collect()
            : $this->checkPlaces()->whereIn('c.id', $anchorIds)->get()->map(fn ($row) => self::place($row))->keyBy('checkId');

        // Each account adds up the flows between its check and the place: forwards from a check before it,
        // backwards from one after it, or from the start with none
        $ranges = [];
        foreach ($accounts as $account) {
            $before = $anchors->get($account->before_check_id);
            $after = $before ? null : $anchors->get($account->after_check_id);
            $ranges[$account->id] = match (true) {
                $before !== null => [[$before->time, $before->id], $place],
                $after !== null => [$place, [$after->time, $after->id]],
                default => [null, $place],
            };
        }

        $flows = $this->flowsWithin($ranges);

        foreach ($accounts as $account) {
            $before = $anchors->get($account->before_check_id);
            $after = $before ? null : $anchors->get($account->after_check_id);
            $flow = (float) ($flows[$account->id] ?? 0);

            $balance = match (true) {
                $before !== null => $account->fromShown($before->balance) + $flow,
                $after !== null => $account->fromShown($after->balance) - $flow,
                default => $flow,
            };

            unset($account->before_check_id, $account->after_check_id);
            $account->setBalance(self::money($balance), $before !== null || $after !== null);
        }

        return $accounts;
    }

    /**
     * The check an account's balance at $place starts from: the latest at or before it, or the earliest after it.
     */
    private function anchor(?array $place, bool $before): QueryBuilder
    {
        $query = DB::table('balance_checks as c')
            ->leftJoin('transactions as ct', 'ct.id', '=', 'c.transaction_id')
            ->whereColumn('c.account_id', 'accounts.id')
            ->select('c.id')
            ->limit(1);

        if ($place !== null) {
            [$time, $id] = $place;
            $before
                ? $query->whereRaw('(' . self::CHECK_TIME . ' < ? or (' . self::CHECK_TIME . ' = ? and ' . self::CHECK_ID . ' <= ?))', [$time, $time, $id])
                : $query->whereRaw('(' . self::CHECK_TIME . ' > ? or (' . self::CHECK_TIME . ' = ? and ' . self::CHECK_ID . ' > ?))', [$time, $time, $id]);
        }

        $direction = $before ? 'desc' : 'asc';

        return $query->orderByRaw(self::CHECK_TIME . " {$direction}, " . self::CHECK_ID . " {$direction}, c.id {$direction}");
    }

    // One account's checks as models, with their place
    private function checksOf(int $accountId): Builder
    {
        return BalanceCheck::query()
            ->from('balance_checks as c')
            ->leftJoin('transactions as ct', 'ct.id', '=', 'c.transaction_id')
            ->where('c.account_id', $accountId)
            ->select('c.*')
            ->selectRaw(self::CHECK_TIME . ' as place_time, ' . self::CHECK_ID . ' as place_id');
    }

    /**
     * Checks with their place: the tied transaction's moment and id, or their own moment after everything at it.
     */
    private function checkPlaces(): QueryBuilder
    {
        return DB::table('balance_checks as c')
            ->leftJoin('transactions as ct', 'ct.id', '=', 'c.transaction_id')
            ->select('c.id', 'c.account_id', 'c.balance', 'c.at', 'ct.created_at as transaction_time', 'ct.id as transaction_id');
    }

    /**
     * The sum of each account's flows within its range ((from, to], either end open with null), in one grouped query.
     *
     * @param  array<int, array{0: ?array{0: string, 1: int}, 1: ?array{0: string, 1: int}}>  $ranges
     * @return Collection<int, float>
     */
    private function flowsWithin(array $ranges): Collection
    {
        if ($ranges === []) {
            return collect();
        }

        return DB::table('transactions')
            ->selectRaw('transactions.account_id, SUM(' . self::FLOW . ') as total')
            ->where(function (QueryBuilder $query) use ($ranges) {
                foreach ($ranges as $accountId => [$from, $to]) {
                    $query->orWhere(function (QueryBuilder $query) use ($accountId, $from, $to) {
                        $query->where('transactions.account_id', $accountId);
                        if ($from !== null) {
                            self::after($query, $from);
                        }
                        if ($to !== null) {
                            self::atOrBefore($query, $to);
                        }
                    });
                }
            })
            ->groupBy('transactions.account_id')
            ->pluck('total', 'account_id')
            ->map(fn ($total) => (float) $total);
    }

    /**
     * The transactions on each day where a check sits before the day's end, so the flows up to it can be added up
     * to the transaction; nothing to read when every check is typed (at the end of its day).
     *
     * @param  Collection<int, Collection<int, object>>  $checks
     * @return array<int, array<string, array<int, array{0: string, 1: int, 2: float}>>> account => day => [time, id, flow]
     */
    private function intraDay(Collection $checks): array
    {
        $days = $checks->flatten(1)
            ->filter(fn ($check) => $check->id !== self::LAST || substr($check->time, 11) !== '23:59:59')
            ->map(fn ($check) => [$check->account, substr($check->time, 0, 10)])
            ->unique(fn (array $pair) => implode('|', $pair))
            ->values();

        if ($days->isEmpty()) {
            return [];
        }

        $rows = DB::table('transactions')
            ->select('transactions.account_id', 'transactions.created_at', 'transactions.id')
            ->selectRaw(self::FLOW . ' as flow')
            ->where(function (QueryBuilder $query) use ($days) {
                foreach ($days as [$accountId, $day]) {
                    $query->orWhere(fn (QueryBuilder $query) => $query
                        ->where('transactions.account_id', $accountId)
                        ->where('transactions.created_at', '>=', "{$day} 00:00:00")
                        ->where('transactions.created_at', '<=', "{$day} 23:59:59"));
                }
            })
            ->get();

        $byDay = [];
        foreach ($rows as $row) {
            $time = (string) $row->created_at;
            $byDay[(int) $row->account_id][substr($time, 0, 10)][] = [$time, (int) $row->id, (float) $row->flow];
        }

        return $byDay;
    }

    // Transactions after a place
    private static function after(QueryBuilder $query, array $place): void
    {
        [$time, $id] = $place;

        $id === self::LAST
            ? $query->where('transactions.created_at', '>', $time)
            : $query->where(fn (QueryBuilder $query) => $query
                ->where('transactions.created_at', '>', $time)
                ->orWhere(fn (QueryBuilder $query) => $query->where('transactions.created_at', '=', $time)->where('transactions.id', '>', $id)));
    }

    // Transactions at or before a place
    private static function atOrBefore(QueryBuilder $query, array $place): void
    {
        [$time, $id] = $place;

        $id === self::LAST
            ? $query->where('transactions.created_at', '<=', $time)
            : $query->where(fn (QueryBuilder $query) => $query
                ->where('transactions.created_at', '<', $time)
                ->orWhere(fn (QueryBuilder $query) => $query->where('transactions.created_at', '=', $time)->where('transactions.id', '<=', $id)));
    }

    /**
     * A check row as a place: its account, its moment and the id it sits after (LAST for a typed check), and its balance.
     */
    private static function place(object $row): object
    {
        $tied = $row->transaction_id !== null;

        return (object) [
            'checkId' => (int) $row->id,
            'account' => (int) $row->account_id,
            'time' => (string) ($tied ? $row->transaction_time : $row->at),
            'id' => $tied ? (int) $row->transaction_id : self::LAST,
            'check' => (int) $row->id,
            'balance' => (float) $row->balance,
        ];
    }

    private static function stamp(Carbon $time): string
    {
        return $time->format('Y-m-d H:i:s');
    }

    // Rounded to the amounts' three places, with no negative zero
    private static function money(float $value): float
    {
        return round($value, 3) + 0.0;
    }
}
