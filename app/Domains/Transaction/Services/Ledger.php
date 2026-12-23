<?php

namespace App\Domains\Transaction\Services;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Category\Models\Category;
use App\Domains\Currency\Services\ExchangeRates;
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
 * Everything is summed in SQL. Totals across accounts or categories add up base_amount, each transaction's amount in
 * the main currency (AMOUNT); an account's own balance, series, checks and gaps stay in its currency (FLOW, amount).
 * Net worth and the other account totals convert each account's balance at the day's rate (ExchangeRates), leaving
 * out an account whose currency has no rate at all.
 *
 * Balances: an account's balance at a moment is the latest balance check at or before it plus the money in and
 * less the money out since; with no check before it, the earliest check after it less what came in between; with
 * no check at all, everything from 0. A transaction sits at (created_at, id). A check's place is `balance_checks.at`
 * (THE PLACEMENT RULE, kept by BalanceReader/TransactionService/TransferService): a typed, statement or AI check,
 * its own moment; an SMS check whose transaction has a time, that transaction's created_at; one whose transaction
 * is at 00:00:00, its SMS's own time that date, else that date's end. Checks tied at the same place sort SMS first,
 * then by sms_id, then by id — the order they came, not necessarily the bank's. Balances are asset-style: a debt
 * (card, loan) is negative here, and Account::shown() flips it to what's owed.
 */
class Ledger
{
    public const DAY = 'day';
    public const MONTH = 'month';

    // How a day's checks compare with the transactions (gaps())
    public const MATCHES = 'matches';
    public const OFF = 'off';
    public const ACCEPTED = 'accepted';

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
     * The accounts each balance adds up once accounts exist, by kind (every kind for net worth, so property and other
     * assets count there and nowhere else). Only accounts not left out of totals, and not closed by then, count.
     */
    public const ACCOUNT_BALANCES = [
        'net_worth' => null,
        'cash' => [Account::CURRENT, Account::CASH],
        'savings' => [Account::SAVINGS],
        'investment' => [Account::INVESTMENT],
    ];

    // What totals across accounts and categories add up: each transaction's amount in the main currency
    public const AMOUNT = 'transactions.base_amount';

    // What a leg moves into its account, in the main currency: in, or less out (movedInto())
    private const MOVED = "CASE WHEN transactions.direction = 'in' THEN transactions.base_amount ELSE -transactions.base_amount END";

    // What a transaction adds to its account's balance, in the account's currency: the amount in, or less the amount out
    public const FLOW = "CASE WHEN transactions.direction = 'in' THEN transactions.amount ELSE -transactions.amount END";

    // THE PLACEMENT RULE: `balance_checks.at` always holds the check's place already (BalanceReader writes it, and
    // keeps it in step with TransactionService/TransferService). The id it sits after: a timed tied check sits
    // right after its own transaction; every other check (untied, or a midnight one moved off its transaction's
    // moment) sits after everything at its moment.
    private const CHECK_TIME = 'c.at';
    private const PLACE_ID = 'CASE WHEN c.transaction_id IS NOT NULL AND ct.created_at = c.at THEN ct.id ELSE 9223372036854775807 END';

    // The id of a place after every transaction at its moment
    private const LAST = PHP_INT_MAX;

    private const TYPE_SCOPES = [
        Category::EXPENSES => 'expenses',
        Category::INCOME => 'income',
        Category::SAVINGS => 'savings',
        Category::INVESTMENT => 'investment',
    ];

    public function __construct(
        private readonly ExchangeRates $rates
    ) {}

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
     * The total of any set of transactions, in the main currency.
     */
    public function sum(Builder $transactions): float
    {
        return (float) $transactions->sum(self::AMOUNT);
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
            ->selectRaw("{$key} as period, SUM(" . self::AMOUNT . ') as total')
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
            ->selectRaw('transactions.brand_id, SUM(' . self::AMOUNT . ') as total, COUNT(*) as count')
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
            ->selectRaw('categories.id, categories.name, categories.color, categories.icon, SUM(' . self::AMOUNT . ') as total, COUNT(*) as count')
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
            ->selectRaw('brands.category_id, SUM(' . self::AMOUNT . ') as total')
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
            ->selectRaw('brands.category_id, DATE(transactions.created_at) as day, SUM(' . self::AMOUNT . ') as total')
            ->groupBy('brands.category_id', 'day')
            ->toBase()
            ->get()
            ->groupBy('category_id')
            ->map(fn (Collection $rows) => $rows->mapWithKeys(fn ($row) => [$row->day => (float) $row->total]));
    }

    // The account kind money put aside at a category type goes to once accounts exist (putAside())
    public const PUT_ASIDE = [Category::SAVINGS => Account::SAVINGS, Category::INVESTMENT => Account::INVESTMENT];

    /**
     * Money put aside within the range, in the main currency: what's at $type's categories (SAVINGS or INVESTMENT)
     * plus what moved into accounts of its kind, net (movedInto()). Two queries.
     */
    public function putAside(string $type, ?array $range = null): float
    {
        $kind = self::PUT_ASIDE[$type];

        return round($this->total($type, $range) + $this->movedInto([$kind], $range)[$kind], 3) + 0.0;
    }

    /**
     * Money moved into accounts of each of $kinds within the range (all time without it), net: the transfer legs
     * arriving on them less those leaving them, in the main currency (base_amount), by kind. A leg whose other side is
     * on an account of the same kind (savings to savings) moved nothing into the kind, so it's left out; a waiting or
     * one-sided leg counts. Accounts left out of totals don't count. One query.
     *
     * @param  array<int, string>  $kinds  account kinds, like Account::SAVINGS
     * @return array<string, float> kind => net amount moved in
     */
    public function movedInto(array $kinds, ?array $range = null): array
    {
        $totals = $this->movedLegs($kinds, $range)
            ->groupBy('accounts.kind')
            ->selectRaw('accounts.kind, SUM(' . self::MOVED . ') as total')
            ->pluck('total', 'kind');

        return collect($kinds)->mapWithKeys(fn (string $kind) => [$kind => round((float) ($totals[$kind] ?? 0), 3) + 0.0])->all();
    }

    /**
     * movedInto() for one kind, per day (Y-m-d) within [from, to], days with nothing left out. One query.
     *
     * @return Collection<string, float>
     */
    public function movedIntoByDay(string $kind, Carbon $from, Carbon $to): Collection
    {
        return $this->movedLegs([$kind], [$from, $to])
            ->groupBy('day')
            ->orderBy('day')
            ->selectRaw('DATE(transactions.created_at) as day, SUM(' . self::MOVED . ') as total')
            ->pluck('total', 'day')
            ->map(fn ($total) => round((float) $total, 3) + 0.0);
    }

    /**
     * The latest moment money moved into an account of $kind within the range (an arriving leg movedInto() counts), and
     * that account's id and name; null when none did. One query.
     *
     * @return ?array{at: string, account: array{id: int, name: string}}
     */
    public function lastMovedInto(string $kind, array $range): ?array
    {
        $row = $this->movedLegs([$kind], $range)
            ->where('transactions.direction', Transaction::IN)
            ->orderByDesc('transactions.created_at')
            ->orderByDesc('transactions.id')
            ->select('transactions.created_at', 'accounts.id', 'accounts.name')
            ->first();

        return $row ? ['at' => (string) $row->created_at, 'account' => ['id' => (int) $row->id, 'name' => (string) $row->name]] : null;
    }

    /**
     * The legs on accounts of $kinds (counted ones) whose other side, if any, is on an account of another kind.
     */
    private function movedLegs(array $kinds, ?array $range): QueryBuilder
    {
        return DB::table('transactions')
            ->join('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->leftJoin('transfers as as_out', 'as_out.out_transaction_id', '=', 'transactions.id')
            ->leftJoin('transfers as as_in', 'as_in.in_transaction_id', '=', 'transactions.id')
            ->leftJoin('transactions as other', 'other.id', '=', DB::raw('COALESCE(as_out.in_transaction_id, as_in.out_transaction_id)'))
            ->leftJoin('accounts as other_account', 'other_account.id', '=', 'other.account_id')
            ->where('transactions.kind', Transaction::TRANSFER)
            ->whereIn('accounts.kind', $kinds)
            ->where('accounts.exclude_from_totals', false)
            ->where(fn (QueryBuilder $query) => $query->whereNull('other_account.kind')->orWhereColumn('other_account.kind', '<>', 'accounts.kind'))
            ->when($range !== null, fn (QueryBuilder $query) => $query->whereBetween('transactions.created_at', $range));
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
     * check each one starts from, those checks, and the flows since. Each also gets its currency's rate on that day
     * (today without $at; Account::rate(), balanceMain()): no query when every account is in the main currency or
     * pegged to it, one otherwise; reading now asks for today's missing rates after the response.
     *
     * @return EloquentCollection<int, Account>
     */
    public function withBalances(?Builder $accounts = null, ?Carbon $at = null): EloquentCollection
    {
        $accounts = $this->balancesAt($accounts ?? Account::query(), $at === null ? null : [self::stamp($at), self::LAST]);
        $rates = $this->rates->ratesOn($accounts->pluck('currency'), $at ?? Carbon::today(), fetchMissing: $at === null);

        foreach ($accounts as $account) {
            $account->setRate($rates[strtoupper((string) $account->currency)] ?? null);
        }

        return $accounts;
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
            ->sort(fn ($a, $b) => [$a->time, $a->id, $a->smsRank, $a->smsId, $a->check] <=> [$b->time, $b->id, $b->smsRank, $b->smsId, $b->check])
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
                '(' . self::CHECK_TIME . ' > ? or (' . self::CHECK_TIME . ' = ? and ' . self::PLACE_ID . ' >= ?))',
                [$after[0], $after[0], $after[1]]
            ))
            ->when($before !== null, fn (Builder $query) => $query->whereRaw(
                '(' . self::CHECK_TIME . ' < ? or (' . self::CHECK_TIME . ' = ? and ' . self::PLACE_ID . ' < ?))',
                [$before[0], $before[0], $before[1]]
            ))
            ->orderByRaw(self::placeOrder('asc'))
            ->get();
    }

    /**
     * The check an account's balance now starts from: the one that sits last. Bound to the account's latest moment
     * first (an index-only MAX(at) lookup), so the full tie-break only ever runs over the handful of checks there.
     */
    public function latestCheck(int $accountId): ?BalanceCheck
    {
        $maxAt = DB::table('balance_checks')->where('account_id', $accountId)->max('at');

        if ($maxAt === null) {
            return null;
        }

        return $this->checksOf($accountId)
            ->where('c.at', $maxAt)
            ->orderByRaw(self::placeOrder('desc'))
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
     * How each account's checks compare with its transactions, for every day since $from (to the end of $to's day,
     * or now) with a check, oldest first. Current, savings, cash and card accounts only: the others' checks are
     * valuations. A day's bank figure is its last check by THE PLACEMENT RULE's order (checks tied at the same
     * place sort SMS first, then by sms_id, then by id — the order they came, not necessarily the bank's); the
     * app's is the previous check day's last (or the window's base) plus the money in and out since, up to that
     * last check.
     *
     * - matches: the day's last check agrees with the app to the cent;
     * - off: it doesn't, a gap of 0.01 or more; bank is still the last check (never an earlier one that happens
     *   to agree: there's no "a day matches when any of its checks agrees" any more);
     * - accepted: any of the day's checks was marked right ("It's right"), the day accepted as a whole;
     * - null: the account's first check, with nothing before it to compare (app and difference null too).
     *
     * The next day always starts from this day's last check, whatever its state — the bank's own word, trusted over
     * the app's running math. Amounts are as the screen shows them (owed for a debt); difference is bank − app.
     * checks are the ids of the day's checks in the order they sit, the last one (check_id) last; since is the
     * moment the app's side counts from (the end of the check before). Three queries however many accounts (none
     * without a compared one).
     *
     * @param  iterable<int, Account>  $accounts
     * @return array<int, array<int, array{day: string, check_id: int, checks: array<int, int>, bank: float, app: ?float, difference: ?float, state: ?string, since: ?string}>>
     */
    public function gaps(iterable $accounts, Carbon $from, ?Carbon $to = null): array
    {
        $accounts = collect($accounts)->filter(fn (Account $account) => $account->isCompared())->keyBy('id');
        $start = $from->copy()->startOfDay();
        $windows = $this->checkWindows($accounts, self::stamp($start), $to?->copy()->endOfDay()->format('Y-m-d H:i:s'));

        return $accounts->map(fn (Account $account) => $this->checkDays($account, $windows[$account->id]))->all();
    }

    /**
     * The cards whose payment is due soon on $today: a card with a statement day and a due day, what it owed at the end
     * of its latest statement date on or before $today, less the money in on it since (payments, transfer legs and
     * refunds), when that's above zero and the first due day after the statement is within the next 5 days, $today
     * included. Read like gaps() (a check stands after everything at its moment), in three queries however many cards
     * (none when no card is close to its due date).
     *
     * @param  iterable<int, Account>  $accounts
     * @return array<int, array{amount: float, on: string, statement: string}> account id => what's left to pay and by when
     */
    public function dueSoon(iterable $accounts, Carbon $today): array
    {
        return $this->attention($accounts, null, $today)['due'];
    }

    /**
     * gaps() since $from (none without it) and dueSoon() on $today from one read: what Needs you, the sidebar and an
     * account's page ask about. Three queries however many accounts, none when no account is compared.
     *
     * @param  iterable<int, Account>  $accounts
     * @return array{gaps: array<int, array<int, array<string, mixed>>>, due: array<int, array{amount: float, on: string, statement: string}>}
     */
    public function attention(iterable $accounts, ?Carbon $from, Carbon $today): array
    {
        $today = $today->copy()->startOfDay();
        $accounts = collect($accounts)->filter(fn (Account $account) => $account->isCompared())->keyBy('id');

        // The cards close to their due date, by their statement and due days alone
        $statements = [];
        foreach ($accounts as $account) {
            $statement = $account->statementDate($today);
            $due = $statement ? $account->dueDateAfter($statement) : null;

            if ($due !== null && $due->gte($today) && $due->lte($today->copy()->addDays(Account::DUE_SOON_DAYS))) {
                $statements[$account->id] = [$statement, $due];
            }
        }

        $read = $from === null ? $accounts->only(array_keys($statements)) : $accounts;
        $starts = array_map(fn (array $dates) => $dates[0], $statements);
        $start = collect([$from?->copy()->startOfDay(), ...array_values($starts)])->filter()->min();

        if ($read->isEmpty() || $start === null) {
            return ['gaps' => [], 'due' => []];
        }

        $windows = $this->checkWindows($read, self::stamp($start), null);
        $gaps = [];

        if ($from !== null) {
            $since = self::stamp($from->copy()->startOfDay());

            foreach ($read as $account) {
                // The days before $from only lead up to it
                $gaps[$account->id] = array_values(array_filter(
                    $this->checkDays($account, $windows[$account->id]),
                    fn (array $day) => $day['day'] . ' 00:00:00' >= $since,
                ));
            }
        }

        $due = [];
        foreach ($statements as $id => [$statement, $dueOn]) {
            $account = $accounts[$id];
            $window = $windows[$id];
            $end = $statement->format('Y-m-d') . ' 23:59:59';
            $owed = $account->toShown($this->balanceInWindow($account, $window, $end));
            $left = round($owed - $window->moneyInAfter($end), 3);

            if (round($left, 2) > 0) {
                $due[$id] = ['amount' => self::money($left), 'on' => $dueOn->toDateString(), 'statement' => $statement->toDateString()];
            }
        }

        return ['gaps' => $gaps, 'due' => $due];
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
        // `at` already holds the check's place (THE PLACEMENT RULE): no join needed
        $check = DB::table('balance_checks')->whereIn('account_id', $accountIds)->min('at');

        $first = collect([$transaction, $check])->filter()->map(fn ($time) => substr((string) $time, 0, 10))->min();

        return $first ?: null;
    }

    /**
     * A balance (net_worth, cash, savings or investment) from the accounts at $at, now without it: the counted
     * accounts of its kinds, each in the main currency at that day's rate (one with no rate at all left out). A
     * moment from the end of today on is now, with everything recorded, as on the accounts' pages.
     */
    public function accountTotal(string $balance, ?Carbon $at = null): float
    {
        $at = $at === null || $at->gte(now()->endOfDay()) ? null : $at;

        return self::money($this->withBalances($this->accountsFor($balance)->counted($at), $at)->sum(fn (Account $account) => $account->balanceMain() ?? 0.0));
    }

    /**
     * The same balance at the end of each of $days (null for now, last), an account counting only while it's
     * counted: not left out of totals, and not closed on or before the day. Each account's balance is converted at
     * that day's rate (today's for now), and one whose currency has no rate at all is left out. One more query when
     * an account's currency floats against the main one.
     *
     * @param  array<int, ?string>  $days
     * @return array<int, float> a total per day
     */
    public function accountTotals(string $balance, array $days): array
    {
        $accounts = $this->accountsFor($balance)->where('exclude_from_totals', false)->get();
        $series = $this->series($accounts, $days);
        $rate = $this->rates->lookup($accounts->pluck('currency'));
        $today = Carbon::today()->toDateString();

        return array_map(function (?string $day, int $i) use ($accounts, $series, $rate, $today) {
            $total = 0.0;

            foreach ($accounts as $account) {
                $closedOn = $account->closed_on?->toDateString();
                $dayRate = $rate((string) $account->currency, $day ?? $today);

                if ($dayRate !== null && ($closedOn === null || ($day !== null && $closedOn > $day))) {
                    $total += $series[$account->id][$i] * $dayRate;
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
     * B7: bound first to the one tier of checks that could possibly win — the floor (or ceiling) right around
     * $place, found by an index-only MAX(at)/MIN(at) lookup — so the full tie-break (which needs the join to
     * transactions) only ever runs over a handful of rows: an index range scan on (account_id, at), not a scan of
     * the account's whole history however long.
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

            $bound = $before
                ? 'c.at >= coalesce((select max(c2.at) from balance_checks c2 where c2.account_id = accounts.id and c2.at < ?), ?) and c.at <= ?'
                : 'c.at <= coalesce((select min(c2.at) from balance_checks c2 where c2.account_id = accounts.id and c2.at > ?), ?) and c.at >= ?';
            $query->whereRaw($bound, [$time, $time, $time]);

            $before
                ? $query->whereRaw('(c.at < ? or (c.at = ? and ' . self::PLACE_ID . ' <= ?))', [$time, $time, $id])
                : $query->whereRaw('(c.at > ? or (c.at = ? and ' . self::PLACE_ID . ' > ?))', [$time, $time, $id]);
        } else {
            // B7: with no place (balance now), bind to the account's latest moment first (an index-only MAX(at)
            // lookup, as latestCheck() does), so the tie-break only sorts the checks sitting at that one moment
            $query->whereRaw('c.at = (select max(c2.at) from balance_checks c2 where c2.account_id = accounts.id)');
        }

        return $query->orderByRaw(self::placeOrder($before ? 'desc' : 'asc'));
    }

    // One account's checks as models, with their place
    private function checksOf(int $accountId): Builder
    {
        return BalanceCheck::query()
            ->from('balance_checks as c')
            ->leftJoin('transactions as ct', 'ct.id', '=', 'c.transaction_id')
            ->where('c.account_id', $accountId)
            ->select('c.*')
            ->selectRaw(self::CHECK_TIME . ' as place_time, ' . self::PLACE_ID . ' as place_id');
    }

    /**
     * The full order checks sit in (THE PLACEMENT RULE's tie-break): by their place (at, then the id it sits
     * after), then, tied, SMS checks before the rest, by sms_id, then by id — the order they came, not necessarily
     * the bank's. $direction is 'asc' for the order they sit in, 'desc' to find the one that sits last.
     */
    private static function placeOrder(string $direction): string
    {
        return self::CHECK_TIME . " {$direction}, " . self::PLACE_ID . " {$direction}, (c.sms_id is null) {$direction}, c.sms_id {$direction}, c.id {$direction}";
    }

    /**
     * What gaps() and dueSoon() read, for each account from $start (Y-m-d 00:00:00) to $end (null for now), in three
     * queries however many accounts: the last check before $start (each account's, by a subquery), the checks since
     * and those, and the flows (one sum per account from its last check up to $start, and each transaction since).
     *
     * @param  Collection<int, Account>  $accounts  keyed by id
     * @return array<int, CheckWindow>
     */
    private function checkWindows(Collection $accounts, string $start, ?string $end): array
    {
        if ($accounts->isEmpty()) {
            return [];
        }

        $ids = $accounts->keys()->all();

        $baseIds = DB::table('accounts')
            ->whereIn('accounts.id', $ids)
            ->select('accounts.id')
            ->selectSub($this->anchor([$start, 0], true), 'base_check_id')
            ->pluck('base_check_id', 'id')
            ->filter()
            ->map(fn ($id) => (int) $id);

        $checks = $this->checkPlaces()
            ->addSelect('c.accepted_at')
            ->where(function (QueryBuilder $query) use ($ids, $start, $end, $baseIds) {
                $query->where(function (QueryBuilder $query) use ($ids, $start, $end) {
                    $query->whereIn('c.account_id', $ids)->whereRaw(self::CHECK_TIME . ' >= ?', [$start]);

                    if ($end !== null) {
                        $query->whereRaw(self::CHECK_TIME . ' <= ?', [$end]);
                    }
                });

                if ($baseIds->isNotEmpty()) {
                    $query->orWhereIn('c.id', $baseIds->values()->all());
                }
            })
            ->get()
            ->map(fn ($row) => (object) [...(array) self::place($row), 'accepted' => $row->accepted_at !== null])
            ->sort(fn ($a, $b) => [$a->time, $a->id, $a->smsRank, $a->smsId, $a->check] <=> [$b->time, $b->id, $b->smsRank, $b->smsId, $b->check])
            ->groupBy('account');

        $bases = $baseIds->map(fn (int $checkId, int $accountId) => ($checks[$accountId] ?? collect())->firstWhere('checkId', $checkId));

        // Before $start, a sum per account from the end of its base's moment (from the start without one); then each
        // transaction since, one UNION ALL
        $before = DB::table('transactions')
            ->selectRaw('transactions.account_id, NULL as created_at, SUM(' . self::FLOW . ') as flow')
            ->where('transactions.created_at', '<', $start)
            ->where(function (QueryBuilder $query) use ($ids, $bases) {
                foreach ($ids as $accountId) {
                    $query->orWhere(function (QueryBuilder $query) use ($accountId, $bases) {
                        $query->where('transactions.account_id', $accountId);

                        if ($base = $bases->get($accountId)) {
                            $query->where('transactions.created_at', '>', $base->time);
                        }
                    });
                }
            })
            ->groupBy('transactions.account_id');

        $since = DB::table('transactions')
            ->selectRaw('transactions.account_id, transactions.created_at, ' . self::FLOW . ' as flow')
            ->whereIn('transactions.account_id', $ids)
            ->where('transactions.created_at', '>=', $start)
            ->when($end !== null, fn (QueryBuilder $query) => $query->where('transactions.created_at', '<=', $end));

        $flows = $before->unionAll($since)->get()->groupBy('account_id');

        $windows = [];
        foreach ($ids as $accountId) {
            $base = $bases->get($accountId);
            $rows = $flows->get($accountId, collect());
            $moments = $rows->whereNotNull('created_at')
                ->map(fn ($row) => [(string) $row->created_at, (float) $row->flow])
                ->sortBy(fn (array $row) => $row[0])
                ->values()
                ->all();

            $windows[$accountId] = new CheckWindow(
                $base,
                ($checks[$accountId] ?? collect())->reject(fn ($check) => $base !== null && $check->checkId === $base->checkId)->values()->all(),
                $start,
                (float) $rows->whereNull('created_at')->sum('flow'),
                $moments,
            );
        }

        return $windows;
    }

    /**
     * One account's check days in its window, as gaps() describes them.
     *
     * B1/B2/B5: a day's bank figure is its last check by THE PLACEMENT RULE's order, full stop — there's no
     * "a day matches when any of its checks agrees", and no earlier-in-the-day accepted check moving where the day
     * starts from: every day starts from the previous check day's last check (window->base, or the previous
     * iteration's own last). A day is `accepted` as a whole when any of its checks (not only the last) was marked
     * right; that doesn't change where the next day starts from either — it always carries the last check's own
     * word forward, trusting the bank over the app's running math, off or not.
     *
     * @return array<int, array{day: string, check_id: int, checks: array<int, int>, bank: float, app: ?float, difference: ?float, state: ?string, since: ?string}>
     */
    private function checkDays(Account $account, CheckWindow $window): array
    {
        // Where the next day starts from: a moment and the balance there (asset-style)
        $previous = $window->base ? [$window->base->time, $account->fromShown($window->base->balance)] : null;
        $days = [];

        foreach (collect($window->checks)->groupBy(fn ($check) => substr($check->time, 0, 10)) as $day => $checks) {
            $checks = $checks->values();
            $last = $checks->last();
            $accepted = $checks->contains(fn ($check) => $check->accepted);

            $result = [
                'day' => (string) $day,
                'check_id' => $last->checkId,
                'checks' => $checks->pluck('checkId')->all(),
                'bank' => $last->balance,
                'app' => null,
                'difference' => null,
                'state' => null,
                'since' => $previous[0] ?? null,
            ];

            if ($previous === null) {
                $days[] = $result;
                $previous = [$last->time, $account->fromShown($last->balance)];

                continue;
            }

            $expected = $previous[1] + $window->upTo($last->time) - $window->upTo($previous[0]);
            $agrees = abs(round($account->fromShown($last->balance) - $expected, 3)) < 0.01;

            $result['app'] = self::money($account->toShown($expected));
            $result['difference'] = self::money(round($last->balance - $account->toShown($expected), 3));
            $result['state'] = match (true) {
                $accepted => self::ACCEPTED,
                $agrees => self::MATCHES,
                default => self::OFF,
            };

            $days[] = $result;
            $previous = [$last->time, $account->fromShown($last->balance)];
        }

        return $days;
    }

    /**
     * An account's balance (asset-style) at the end of the moment $time within its window, as balances are read: the
     * latest check at or before it plus the flows since, else the earliest check after it less the flows between,
     * else every flow from the start.
     */
    private function balanceInWindow(Account $account, CheckWindow $window, string $time): float
    {
        $checks = array_values(array_filter([$window->base, ...$window->checks]));
        $before = null;
        $after = null;

        foreach ($checks as $check) {
            if ($check->time <= $time) {
                $before = $check;
            } elseif ($after === null) {
                $after = $check;
            }
        }

        return match (true) {
            $before !== null => $account->fromShown($before->balance) + $window->upTo($time) - $window->upTo($before->time),
            $after !== null => $account->fromShown($after->balance) - ($window->upTo($after->time) - $window->upTo($time)),
            default => $window->upTo($time),
        };
    }

    /**
     * Checks with their place: `at`, and the id they sit after (PLACE_ID: a timed tied transaction's own id, or
     * LAST for everything else).
     */
    private function checkPlaces(): QueryBuilder
    {
        return DB::table('balance_checks as c')
            ->leftJoin('transactions as ct', 'ct.id', '=', 'c.transaction_id')
            ->select('c.id', 'c.account_id', 'c.balance', 'c.at', 'c.sms_id')
            ->selectRaw(self::PLACE_ID . ' as place_id');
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
     * A check row as a place: its account, its moment (`at`) and the id it sits after (PLACE_ID: LAST for anything
     * but a timed tied check), its balance, and the extra tie-break fields (smsRank, smsId) THE PLACEMENT RULE
     * orders ties by.
     */
    private static function place(object $row): object
    {
        $smsId = isset($row->sms_id) && $row->sms_id !== null ? (int) $row->sms_id : null;

        return (object) [
            'checkId' => (int) $row->id,
            'account' => (int) $row->account_id,
            'time' => (string) $row->at,
            'id' => (int) $row->place_id,
            'smsRank' => $smsId === null ? 1 : 0,
            'smsId' => $smsId ?? self::LAST,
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
