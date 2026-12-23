<?php

namespace App\Domains\Account\Services;

use App\BusinessLogic\SmsTemplates;
use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Domains\Transaction\Services\TransactionService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountService
{
    public const PERIODS = ['1m', '6m', '1y', 'all'];
    public const NET_WORTH_PERIODS = ['1y', 'all'];

    // Transactions on an account's page at a time
    public const ACTIVITY_PAGE = 50;

    // New numbers Needs you lists with their detail
    public const NEW_NUMBERS = 20;

    // Gaps this many days back are asked about (Needs you, the sidebar, an account's status); older ones are let be
    public const GAP_DAYS = 60;

    // What "Add the difference" records: money the app has that the bank doesn't, or the other way round
    public const UNIDENTIFIED_PAYMENT = 'Unidentified Payment';
    public const UNIDENTIFIED_INCOME = 'Unidentified Income';

    // Stands for the account being added or edited while past transactions are matched
    private const ASKED = 0;

    public function __construct(
        private readonly Ledger $ledger,
        private readonly BalanceReader $balanceReader,
        private readonly TransactionService $transactions,
        private readonly BrandMatcher $brands,
        private readonly ExchangeRates $rates,
    ) {}

    /**
     * Every account with its balance, open ones by group, closed ones apart, and net worth: what the
     * Accounts page shows, with what attention() says about the open ones. Six queries, however many accounts (one
     * more for today's rates when an account's currency floats against the main one). Group totals and net worth are
     * in the main currency, each account at today's rate; one with no rate at all is left out (its rate is null).
     *
     * @return array{net_worth: float, groups: array<int, array{key: string, label: string, total: float, accounts: Collection<int, Account>}>, closed: Collection<int, Account>, attention: array{off_by: array<int, array<string, mixed>>, due: array<int, array{amount: float, on: string}>}}
     */
    public function overview(): array
    {
        $accounts = $this->sorted($this->ledger->withBalances());
        $open = $accounts->reject(fn (Account $account) => $account->isClosed());
        $counted = fn (Account $account) => ! $account->exclude_from_totals;

        $groups = [];
        foreach (Account::GROUPS as $key => $kinds) {
            $members = $open->filter(fn (Account $account) => $account->group() === $key)->values();

            if ($members->isEmpty()) {
                continue;
            }

            $groups[] = [
                'key' => $key,
                'label' => Account::GROUP_LABELS[$key],
                // In shown units: what cards and loans owe, as a positive amount; in the main currency
                'total' => round($members->filter($counted)->sum(fn (Account $account) => $account->shownMain() ?? 0.0), 3) + 0.0,
                'accounts' => $members,
            ];
        }

        return [
            'net_worth' => $this->netWorthOf($open),
            'groups' => $groups,
            'closed' => $accounts->filter(fn (Account $account) => $account->isClosed())->values(),
            // The open accounts' latest gaps and cards due soon, by account id
            'attention' => $this->attention($open),
        ];
    }

    /**
     * The open accounts for the sidebar, in the Accounts page's order, with their balances (three queries), and
     * whether each needs a look: a gap with its bank or a card due soon (three more, bounded to the last 60 days).
     * Each in its own currency (shown), and in the main one at today's rate (balance_main, shown units; null with no
     * rate at all), so the list adds up; one more query for the rates when a currency floats against the main one.
     *
     * @return array<int, array{id: int, name: string, kind: string, group: string, shown: float, is_debt: bool, attention: bool, currency: string, rate: ?float, balance_main: ?float}>
     */
    public function navigation(): array
    {
        return $this->sidebar()['accounts'];
    }

    /**
     * navigation()'s accounts with the net worth they add up to, the Accounts page's figure (overview()'s net_worth),
     * from the same balances: no query more.
     *
     * @return array{accounts: array<int, array{id: int, name: string, kind: string, group: string, shown: float, is_debt: bool, attention: bool, currency: string, rate: ?float, balance_main: ?float}>, net_worth: float}
     */
    public function sidebar(): array
    {
        $accounts = $this->sorted($this->ledger->withBalances(Account::query()->open()));
        $attention = $this->attention($accounts);

        return [
            'accounts' => $accounts
                ->map(fn (Account $account) => [
                    'id' => $account->id,
                    'name' => $account->name,
                    'kind' => $account->kind,
                    'group' => $account->group(),
                    'shown' => $account->shown(),
                    'is_debt' => $account->isDebt(),
                    // In Needs you's off_by or due_soon
                    'attention' => isset($attention['off_by'][$account->id]) || isset($attention['due'][$account->id]),
                    'currency' => $account->currency,
                    'rate' => $account->rate(),
                    'balance_main' => $account->shownMain(),
                ])
                ->values()
                ->all(),
            'net_worth' => $this->netWorthOf($accounts),
        ];
    }

    /**
     * What the open accounts $open add up to in the main currency: those counted in totals, each at today's rate (one
     * with no rate at all left out, never counted one for one), debts negative. The Accounts page and the sidebar
     * both read it here, so they can't disagree.
     *
     * @param  Collection<int, Account>  $open
     */
    private function netWorthOf(Collection $open): float
    {
        return round($open
            ->reject(fn (Account $account) => $account->exclude_from_totals)
            ->sum(fn (Account $account) => $account->balanceMain() ?? 0.0), 3) + 0.0;
    }

    /**
     * What Needs you, the sidebar and the Accounts page ask about $accounts (pass the open ones): each one's latest
     * gap with its bank not marked right in the last 60 days (off_by: the check, its day, the bank's and the app's
     * balance as the screen shows them, and bank − app), and each card due soon (due: what's left to pay and the
     * day). By account id. Three queries however many accounts, none without a compared one (Ledger::attention()).
     *
     * @param  iterable<int, Account>  $accounts
     * @return array{off_by: array<int, array{check_id: int, day: string, bank: float, app: float, difference: float}>, due: array<int, array{amount: float, on: string}>}
     */
    public function attention(iterable $accounts): array
    {
        $today = Carbon::today();
        $read = $this->ledger->attention($accounts, $today->copy()->subDays(self::GAP_DAYS), $today);
        $offBy = [];

        foreach ($read['gaps'] as $accountId => $days) {
            $gap = collect($days)->last(fn (array $day) => $day['state'] === Ledger::OFF);

            if ($gap !== null) {
                $offBy[$accountId] = [
                    'check_id' => $gap['check_id'],
                    'day' => $gap['day'],
                    'bank' => $gap['bank'],
                    'app' => $gap['app'],
                    'difference' => $gap['difference'],
                ];
            }
        }

        return [
            'off_by' => $offBy,
            'due' => array_map(fn (array $due) => ['amount' => $due['amount'], 'on' => $due['on']], $read['due']),
        ];
    }

    /**
     * How the account stands with its bank, for its page: status (off: its latest gap not marked right in the last
     * 60 days, with its day, bank − app and check; matches: the day of $lastCheck, its latest, itself within the last
     * 60 days; none: no checks, a kind whose checks are valuations, or a last check older than that, with nothing
     * recent enough to say either way — the page falls back to naming when it was last checked) and, for a card due
     * soon, what's left to pay and the day. Three queries.
     *
     * @return array{status: array{state: string, day: ?string, difference: ?float, check_id: ?int}, due: ?array{amount: float, on: string}}
     */
    public function standing(Account $account, ?BalanceCheck $lastCheck): array
    {
        $none = ['state' => 'none', 'day' => null, 'difference' => null, 'check_id' => null];

        if (! $account->isCompared()) {
            return ['status' => $none, 'due' => null];
        }

        $attention = $this->attention([$account]);
        $gap = $attention['off_by'][$account->id] ?? null;
        $lastDay = $lastCheck !== null ? substr((string) ($lastCheck->place_time ?? $lastCheck->at), 0, 10) : null;

        // B8: a check so old it's outside the window Needs you itself asks about is no word either way, not a false "matches"
        $status = match (true) {
            $gap !== null => ['state' => 'off', 'day' => $gap['day'], 'difference' => $gap['difference'], 'check_id' => $gap['check_id']],
            $lastDay !== null && $lastDay >= Carbon::today()->subDays(self::GAP_DAYS)->toDateString() => ['state' => 'matches', 'day' => $lastDay, 'difference' => null, 'check_id' => null],
            default => $none,
        };

        return ['status' => $status, 'due' => $attention['due'][$account->id] ?? null];
    }

    /**
     * The gap before a check, as a transaction on its account on that check's day: money out at "Unidentified
     * Payment" when the app holds more than the bank said, money in at "Unidentified Income" when the bank holds
     * more, for the difference (brands matched like an SMS merchant, made without a category when there's none; a
     * brand in a category of the other kind takes it as a refund, as any transaction). The check must be its day's
     * last and off (422 under check otherwise); $difference is bank − app as the screen showed it when "Add the
     * difference" was tapped, and must still be what the server reads now (422 under difference, nothing written,
     * when the balances moved since). The write sits at 00:00:00 of the check's day: always before the check itself
     * under THE PLACEMENT RULE (Ledger), whatever time of day it actually sits at. The day is then read again, and
     * anything but a match (422 under difference) rolls the write back — the handler's DB::transaction.
     *
     * @return array{transaction: Transaction, account: Account}
     */
    public function addDifference(int $checkId, float $difference): array
    {
        $check = BalanceCheck::query()->lockForUpdate()->findOrFail($checkId);
        $account = Account::query()->findOrFail($check->account_id);
        $day = $this->dayOf($check);
        $gap = collect($this->ledger->gaps([$account], $day, $day)[$account->id] ?? [])->firstWhere('check_id', $check->id);

        if ($gap === null || $gap['state'] !== Ledger::OFF) {
            throw ValidationException::withMessages(['check' => 'This balance agrees with the transactions: there\'s no difference to add.']);
        }

        // B3: the server's own word over a possibly stale screen; nothing written when they disagree by half a cent or more
        if (abs(round($gap['difference'] - $difference, 3)) >= 0.005) {
            throw ValidationException::withMessages(['difference' => 'The balances changed since. Look again.']);
        }

        // Asset-style: below zero, the app holds more than the bank (or owes less), so money left that it doesn't know of
        $missing = $account->fromShown($gap['difference']);
        $direction = $missing < 0 ? Transaction::OUT : Transaction::IN;
        $brand = $this->brands->matchOrCreate($missing < 0 ? self::UNIDENTIFIED_PAYMENT : self::UNIDENTIFIED_INCOME);

        $transaction = $this->transactions->create(
            amount: abs($missing),
            brandId: $brand->id,
            // B2: the start of the check's day, which always counts before it under THE PLACEMENT RULE
            createdAt: $day->copy()->startOfDay()->format('Y-m-d H:i:s'),
            accountId: $account->id,
            direction: $direction,
        );

        // B2: something else must have moved too if this alone didn't settle it; the handler rolls the write back
        $after = collect($this->ledger->gaps([$account], $day, $day)[$account->id] ?? [])->firstWhere('check_id', $check->id);

        if (($after['state'] ?? null) !== Ledger::MATCHES) {
            throw ValidationException::withMessages(['difference' => "Adding it didn't settle the difference. Look again."]);
        }

        return ['transaction' => $transaction, 'account' => $this->find($account->id)];
    }

    /**
     * "It's right": the owner says the check is right, so the gap before it is no longer asked about and the days
     * after start from it. Returns its account with its balance.
     */
    public function acceptCheck(int $checkId): Account
    {
        $check = BalanceCheck::query()->lockForUpdate()->findOrFail($checkId);

        if ($check->accepted_at === null) {
            $check->update(['accepted_at' => now()]);
        }

        return $this->find($check->account_id);
    }

    /**
     * Every account with its balance now, open ones first, each in the Accounts page's order: three queries.
     *
     * @return EloquentCollection<int, Account>
     */
    public function all(): EloquentCollection
    {
        return $this->sorted($this->ledger->withBalances())->sortBy(fn (Account $account) => $account->isClosed() ? 1 : 0)->values();
    }

    /**
     * One account with its balance now.
     */
    public function find(int $id): Account
    {
        $account = $this->ledger->withBalances(Account::query()->whereKey($id))->first();

        if (! $account) {
            throw (new ModelNotFoundException)->setModel(Account::class, [$id]);
        }

        return $account;
    }

    /**
     * The check the balance now starts from: the latest one.
     */
    public function lastCheck(Account $account): ?BalanceCheck
    {
        return $this->ledger->latestCheck($account->id);
    }

    /**
     * How many transactions are on the account and how many checks it has: what deleting it would leave
     * without an account, and remove.
     *
     * @return array{transactions: int, checks: int}
     */
    public function counts(Account $account): array
    {
        return [
            'transactions' => Transaction::query()->where('account_id', $account->id)->count(),
            'checks' => BalanceCheck::query()->where('account_id', $account->id)->count(),
        ];
    }

    /**
     * A new account. $balance, as the screen shows it (owed for a debt), becomes its first check, at the end of
     * $on (today without it), or at $time on the owner's own today so later transactions that day still count.
     *
     * @param  array<int, string|int>  $numbers
     */
    public function create(
        string $name,
        string $kind,
        array $numbers = [],
        ?float $creditLimit = null,
        ?int $statementDay = null,
        ?int $dueDay = null,
        bool $excludeFromTotals = false,
        ?float $balance = null,
        ?string $on = null,
        ?string $time = null,
        string $source = BalanceCheck::TYPED,
        ?string $currency = null,
    ): Account {
        $numbers = $this->checkedNumbers($numbers);

        $account = Account::create([
            'name' => $name,
            'kind' => $kind,
            // Its balance, checks and transactions are in it; the main currency without one
            'currency' => strtoupper($currency ?? ExchangeRates::main()),
            'numbers' => $numbers,
            'credit_limit' => $creditLimit,
            'statement_day' => $statementDay,
            'due_day' => $dueDay,
            'exclude_from_totals' => $excludeFromTotals,
            // Last in its group
            'position' => (int) Account::query()->whereIn('kind', Account::GROUPS[Account::groupOf($kind)])->max('position') + 1,
        ]);

        if ($balance !== null) {
            $this->addCheck($account, $balance, $on ?? Carbon::today()->toDateString(), $time, $source);
        }

        return $this->find($account->id);
    }

    /**
     * Changes the fields given (name, kind, currency, numbers, credit_limit, statement_day, due_day,
     * exclude_from_totals); a field given as null is cleared. The currency changes only while the account has no
     * transactions (422 on currency otherwise): their amounts, and its checks, are in the one it has. A card's SMS
     * checks are read against its credit_limit, and a kind decides whether its checks hold a balance at all, so
     * changing either re-reads every SMS check already stored on the account (BalanceReader::reread()).
     */
    public function update(int $id, array $changes): Account
    {
        $account = Account::query()->lockForUpdate()->findOrFail($id);
        $fields = array_intersect_key($changes, array_flip(['name', 'kind', 'currency', 'numbers', 'credit_limit', 'statement_day', 'due_day', 'exclude_from_totals']));

        if (array_key_exists('currency', $fields)) {
            $fields['currency'] = strtoupper((string) ($fields['currency'] ?? ExchangeRates::main()));

            if ($fields['currency'] !== strtoupper((string) $account->currency) && Transaction::query()->where('account_id', $account->id)->exists()) {
                throw ValidationException::withMessages(['currency' => "{$account->name} has transactions in {$account->currency}, so its currency stays. Add a new account for {$fields['currency']}."]);
            }
        }

        if (array_key_exists('numbers', $fields)) {
            $fields['numbers'] = $this->checkedNumbers($fields['numbers'] ?? [], $account->id);
        }

        if (array_key_exists('exclude_from_totals', $fields)) {
            $fields['exclude_from_totals'] = (bool) $fields['exclude_from_totals'];
        }

        $before = ['credit_limit' => $account->credit_limit, 'kind' => $account->kind];
        $account->update($fields);

        if ($account->credit_limit !== $before['credit_limit'] || $account->kind !== $before['kind']) {
            $this->balanceReader->reread($account);
        }

        return $this->find($account->id);
    }

    /**
     * Closed on $on (today without it): off the sidebar and pickers, still counted in the months before, and
     * still found by its numbers, so a late SMS lands on it.
     */
    public function close(int $id, ?string $on = null): Account
    {
        Account::query()->findOrFail($id)->update(['closed_on' => $on ?? Carbon::today()->toDateString()]);

        return $this->find($id);
    }

    public function reopen(int $id): Account
    {
        Account::query()->findOrFail($id)->update(['closed_on' => null]);

        return $this->find($id);
    }

    /**
     * Never cascades: the account's transactions stay, without an account, its checks go, and goals that track it
     * stop tracking it. Returns what changed (the goal_account rows whole, so an undo can put them back).
     *
     * @return array{account: Account, transaction_ids: array<int, int>, checks: array<int, array<string, mixed>>, goal_account: array<int, array<string, mixed>>}
     */
    public function delete(int $id): array
    {
        $account = Account::query()->lockForUpdate()->findOrFail($id);

        $transactionIds = Transaction::query()->where('account_id', $id)->orderBy('id')->pluck('id')->all();
        // Their base_amount stays: the money was in the account's currency, so the totals don't jump when it goes
        Transaction::query()->where('account_id', $id)->update(['account_id' => null]);

        $checks = DB::table('balance_checks')->where('account_id', $id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        BalanceCheck::query()->where('account_id', $id)->delete();

        $goalAccounts = DB::table('goal_account')->where('account_id', $id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        DB::table('goal_account')->where('account_id', $id)->delete();

        // Through Eloquent, so the matcher drops the account from its list
        $account->delete();

        return [
            'account' => $account,
            'transaction_ids' => $transactionIds,
            'checks' => $checks,
            'goal_account' => $goalAccounts,
        ];
    }

    /**
     * "On $on the balance was $balance", as the screen shows it (owed for a debt): a check at the end of that
     * day, or at $time (the owner's own wall clock) when $on is their today, so a transaction typed in later
     * the same day still counts.
     */
    public function addCheck(Account $account, float $balance, string $on, ?string $time = null, string $source = BalanceCheck::TYPED): BalanceCheck
    {
        return BalanceCheck::create([
            'account_id' => $account->id,
            'at' => Carbon::parse($on)->format('Y-m-d') . ' ' . ($time ?? '23:59:59'),
            'balance' => $balance,
            'source' => $source,
        ]);
    }

    /**
     * Removes a check; returns its account.
     */
    public function deleteCheck(int $id): Account
    {
        $check = BalanceCheck::query()->findOrFail($id);
        $check->delete();

        return $this->find($check->account_id);
    }

    /**
     * Transactions without an account whose SMS names one of $numbers, and how many of them are on another
     * account already (left alone). $accountId is the account being edited, whose own numbers $numbers replace.
     *
     * @param  array<int, string|int>  $numbers
     * @return array{count: int, elsewhere: int}
     */
    public function pastTransactions(array $numbers, ?int $accountId = null): array
    {
        [$unassigned, $elsewhere] = $this->matchPast($numbers, $accountId);

        return ['count' => count($unassigned), 'elsewhere' => $elsewhere];
    }

    /**
     * Puts the transactions without an account whose SMS names one of the account's numbers on it. Returns how many moved.
     */
    public function assignPast(int $id): int
    {
        $account = Account::query()->findOrFail($id);

        return $this->moveUnassigned($account, $account->numbers ?? []);
    }

    /**
     * Adds a card or account number to the account (3 to 6 digits, on no other account: 422 on number otherwise),
     * and puts every transaction without an account whose SMS names it on the account, in the direction its
     * template gives. Returns the account, with its balance, and how many moved.
     *
     * @return array{account: Account, moved: int}
     */
    public function addNumber(int $id, string $number): array
    {
        $account = Account::query()->lockForUpdate()->findOrFail($id);
        $number = trim($number);

        try {
            $numbers = $this->checkedNumbers([...array_map('strval', $account->numbers ?? []), $number], $account->id);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['number' => $exception->errors()['numbers'] ?? [$exception->getMessage()]]);
        }

        $account->update(['numbers' => $numbers]);

        return ['account' => $this->find($account->id), 'moved' => $this->moveUnassigned($account, [$number])];
    }

    /**
     * The card and account numbers that SMS of transactions without an account name, which no account has (as
     * AccountMatcher reads them: the {account}'s last run of digits, else the {card}'s), most recent first: how
     * many there are, and the first $limit with how many transactions each has and the latest one's brand and
     * day. Nothing until an open account exists. Three queries however many transactions: the accounts' numbers,
     * the SMS values grouped in SQL, and the latest transaction of each number listed.
     *
     * @return array{count: int, items: array<int, array{number: string, transactions: int, brand: ?string, created_at: string}>}
     */
    public function newNumbers(int $limit = self::NEW_NUMBERS): array
    {
        $accounts = Account::query()->get(['id', 'numbers', 'closed_on']);

        if (! $accounts->contains(fn (Account $account) => ! $account->isClosed())) {
            return ['count' => 0, 'items' => []];
        }

        // A closed account is still found by its numbers, so its numbers aren't new
        $owners = [];
        foreach ($accounts as $account) {
            foreach ($account->numbers ?? [] as $number) {
                $owners[(string) $number] ??= $account->id;
            }
        }

        $accountValue = self::smsValue('account');
        $cardValue = self::smsValue('card');
        $unassigned = fn () => DB::table('sms')
            ->join('transactions', 'transactions.id', '=', 'sms.transaction_id')
            ->whereNull('transactions.account_id');

        $groups = $unassigned()
            ->where(fn ($query) => $query->whereRaw("{$accountValue} is not null")->orWhereRaw("{$cardValue} is not null"))
            ->selectRaw("{$accountValue} as account_value, {$cardValue} as card_value, COUNT(DISTINCT transactions.id) as transaction_count, MAX(transactions.created_at) as latest_at")
            ->groupByRaw("{$accountValue}, {$cardValue}")
            ->get();

        $numbers = [];
        foreach ($groups as $group) {
            $number = self::unownedNumber($group->account_value, $group->card_value, $owners);

            if ($number === null) {
                continue;
            }

            $latest = (string) $group->latest_at;
            $numbers[$number] ??= ['number' => $number, 'transactions' => 0, 'latest_at' => $latest];
            $numbers[$number]['transactions'] += (int) $group->transaction_count;
            $numbers[$number]['latest_at'] = max($numbers[$number]['latest_at'], $latest);
        }

        $listed = collect($numbers)
            ->sortBy([['latest_at', 'desc'], ['number', 'asc']])
            ->take($limit)
            ->values();

        if ($listed->isEmpty()) {
            return ['count' => 0, 'items' => []];
        }

        // The transactions at each listed number's latest moment, of which the one naming that number is its latest
        $latest = $unassigned()
            ->leftJoin('brands', 'brands.id', '=', 'transactions.brand_id')
            ->whereIn('transactions.created_at', $listed->pluck('latest_at')->unique()->values()->all())
            ->selectRaw("transactions.id, transactions.created_at, brands.name as brand, {$accountValue} as account_value, {$cardValue} as card_value")
            ->orderByDesc('transactions.id')
            ->get();

        return [
            'count' => count($numbers),
            'items' => $listed->map(function (array $item) use ($latest, $owners) {
                $row = $latest->first(fn ($row) => (string) $row->created_at === $item['latest_at']
                    && self::unownedNumber($row->account_value, $row->card_value, $owners) === $item['number']);

                return [
                    'number' => $item['number'],
                    'transactions' => $item['transactions'],
                    'brand' => $row?->brand,
                    'created_at' => substr($item['latest_at'], 0, 10),
                ];
            })->all(),
        ];
    }

    /**
     * Puts the transactions without an account whose SMS names one of $numbers on the account, each in the
     * direction a new SMS would get, and reads the balances their SMS carry as checks. Returns how many moved.
     *
     * @param  array<int, string|int>  $numbers
     */
    private function moveUnassigned(Account $account, array $numbers): int
    {
        [$unassigned] = $this->matchPast($numbers, $account->id);
        $moved = 0;

        // Moved rows take the direction a new SMS would get: the migration's backfill could only guess it from the brand.
        // preserveKeys: groupBy re-indexes a group from 0 otherwise, losing the transaction ids its keys are
        foreach (collect($unassigned)->groupBy(fn (string $direction) => $direction, true) as $direction => $group) {
            foreach (array_chunk($group->keys()->all(), 1000) as $ids) {
                $moved += Transaction::query()->whereIn('id', $ids)->whereNull('account_id')->update(['account_id' => $account->id, 'direction' => $direction]);
            }
        }

        // B4: refresh whatever the account's currency is — an isInMainCurrency() guard here skipped refreshing
        // rows moved by number onto the last main-currency account standing, leaving their base_amount stale
        if ($moved > 0) {
            $this->rates->refresh(array_keys($unassigned));
        }

        // The balances their SMS carry come with them (only those now on an account are read)
        $this->balanceReader->follow(array_keys($unassigned));

        return $moved;
    }

    /**
     * A page of an account's activity, newest first: up to 50 transactions, each with the balance right after it,
     * and the checks among them. $before is the cursor the previous page gave.
     *
     * Each check carries how it compares (checkStates()).
     *
     * @return array{items: array<int, array{type: string, at: Carbon, balance: float, transaction?: Transaction, check?: BalanceCheck, state?: ?string, difference?: ?float}>, next: ?string}
     */
    public function activity(Account $account, ?string $before = null): array
    {
        $cursor = self::fromCursor($before);

        $transactions = $this->ledger->ofAccount($account->id)
            ->with('brand.category')
            ->when($cursor !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('created_at', '<', $cursor[0])
                ->orWhere(fn (Builder $query) => $query->where('created_at', '=', $cursor[0])->where('id', '<', $cursor[1]))))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::ACTIVITY_PAGE + 1)
            ->get();

        $more = $transactions->count() > self::ACTIVITY_PAGE;
        $page = $transactions->take(self::ACTIVITY_PAGE);

        // Every one is on this account; its legs show their transfer (the other side's account), loaded at once
        $page->each(fn (Transaction $transaction) => $transaction->setRelation('account', $account));
        Transaction::loadTransfers($page);
        $oldest = $more ? $page->last() : null;
        $oldestPlace = $oldest ? [$oldest->created_at->format('Y-m-d H:i:s'), $oldest->id] : null;

        // The checks between this page's oldest transaction and the previous page's; the last page takes every one before
        $checks = $this->ledger->checksBetween($account->id, $oldestPlace, $cursor);
        $states = $this->checkStates($account, $checks);

        // Walked from the balance just before the page, oldest first: a transaction adds its flow, a check sets the balance
        $balance = $oldestPlace
            ? $this->ledger->balanceAt($account, $oldestPlace[0], $oldestPlace[1] - 1)
            : $this->ledger->balanceAt($account, '0001-01-01 00:00:00', 0);

        $items = $page->map(fn (Transaction $transaction) => [
            'sort' => [$transaction->created_at->format('Y-m-d H:i:s'), $transaction->id, 0, 0],
            'type' => 'transaction',
            'transaction' => $transaction,
        ])->concat($checks->map(fn (BalanceCheck $check) => [
            'sort' => [(string) $check->place_time, (int) $check->place_id, 1, $check->id],
            'type' => 'check',
            'check' => $check,
        ]))->sort(fn (array $a, array $b) => $a['sort'] <=> $b['sort'])->values()->map(function (array $item) use ($account, $states, &$balance) {
            if ($item['type'] === 'transaction') {
                $balance += Ledger::flowOf($item['transaction']);

                return ['type' => 'transaction', 'at' => $item['transaction']->created_at, 'balance' => $account->toShown(round($balance, 3)), 'transaction' => $item['transaction']];
            }

            $balance = $account->fromShown($item['check']->balance);
            [$state, $difference] = $states[$item['check']->id] ?? [null, null];

            return ['type' => 'check', 'at' => $item['check']->at, 'balance' => $item['check']->balance, 'check' => $item['check'], 'state' => $state, 'difference' => $difference];
        });

        return [
            'items' => $items->reverse()->values()->all(),
            'next' => $oldest ? self::toCursor($oldest) : null,
        ];
    }

    /**
     * An account's balance over a period, as the screen shows it: every day for a month, every week for six
     * months, and month ends for a year or all of it, from the first day it has anything; the last point is now.
     *
     * @return array<int, array{date: string, value: float}>
     */
    public function series(Account $account, string $period): array
    {
        $first = $this->ledger->firstDay([$account->id]);

        if ($first === null) {
            return [];
        }

        $days = $this->days($period, $first);
        $values = $this->ledger->series([$account], $days)[$account->id];

        return $this->points($days, array_map(fn (float $value) => $account->toShown($value), $values));
    }

    /**
     * Net worth at each month end, from the first month any counted account has a transaction or a check (the last
     * year's at most for 1y); the last point is now. Asset-style.
     *
     * @return array<int, array{date: string, value: float}>
     */
    public function netWorthSeries(string $period): array
    {
        $first = $this->ledger->firstAccountDay('net_worth');

        if ($first === null) {
            return [];
        }

        $days = $this->days($period, $first);

        return $this->points($days, $this->ledger->accountTotals('net_worth', $days));
    }

    /**
     * How each of these checks (one account's, with their place_time) compares, by check id: [state, difference].
     * A day's last check carries the day's state (Ledger::gaps(): matches, off or accepted, with bank − app as the
     * screen shows it; null for the first check, with nothing before it); the day's earlier checks read accepted when
     * marked right, matches when the day matches, and null otherwise (only a day's end is compared). Nothing for a
     * kind whose checks are valuations. Three queries for the days the checks span.
     *
     * @param  iterable<int, BalanceCheck>  $checks
     * @return array<int, array{0: ?string, 1: ?float}>
     */
    private function checkStates(Account $account, iterable $checks): array
    {
        $days = collect($checks)->map(fn (BalanceCheck $check) => substr((string) $check->place_time, 0, 10))->filter()->sort()->values();

        if (! $account->isCompared() || $days->isEmpty()) {
            return [];
        }

        $states = [];
        $accepted = collect($checks)->filter(fn (BalanceCheck $check) => $check->accepted_at !== null)->keyBy('id');

        foreach ($this->ledger->gaps([$account], Carbon::parse($days->first()), Carbon::parse($days->last()))[$account->id] ?? [] as $day) {
            foreach ($day['checks'] as $checkId) {
                $states[$checkId] = match (true) {
                    $checkId === $day['check_id'] => [$day['state'], $day['state'] === null ? null : $day['difference']],
                    $accepted->has($checkId) => [Ledger::ACCEPTED, null],
                    $day['state'] === Ledger::MATCHES => [Ledger::MATCHES, null],
                    default => [null, null],
                };
            }
        }

        return $states;
    }

    // The day a check stands on: its transaction's, or its own
    private function dayOf(BalanceCheck $check): Carbon
    {
        $time = $check->transaction_id !== null
            ? DB::table('transactions')->where('id', $check->transaction_id)->value('created_at')
            : null;

        return Carbon::parse(substr((string) ($time ?? $check->at->format('Y-m-d H:i:s')), 0, 10));
    }

    /**
     * The accounts in the order the pages list them: by group, then position, then name.
     *
     * @param  EloquentCollection<int, Account>  $accounts
     * @return EloquentCollection<int, Account>
     */
    private function sorted(EloquentCollection $accounts): EloquentCollection
    {
        $groups = array_flip(array_keys(Account::GROUPS));

        return $accounts->sortBy([
            fn (Account $a, Account $b) => $groups[$a->group()] <=> $groups[$b->group()],
            fn (Account $a, Account $b) => $a->position <=> $b->position,
            fn (Account $a, Account $b) => strcasecmp($a->name, $b->name),
            fn (Account $a, Account $b) => $a->id <=> $b->id,
        ])->values();
    }

    /**
     * The days a period's points fall on ('Y-m-d', oldest first) from its first day with anything, then null for now.
     *
     * @return array<int, ?string>
     */
    private function days(string $period, string $first): array
    {
        $today = Carbon::today();
        $first = Carbon::parse($first)->startOfDay();
        $start = match ($period) {
            '1m' => $today->copy()->subMonthNoOverflow(),
            '6m' => $today->copy()->subMonthsNoOverflow(6),
            '1y' => $today->copy()->startOfMonth()->subMonthsNoOverflow(11),
            default => $first,
        };
        $cursor = $start->max($first);
        $days = [];

        while (true) {
            $end = match ($period) {
                '1m' => $cursor->copy(),
                '6m' => $cursor->copy()->endOfWeek(Carbon::SUNDAY),
                default => $cursor->copy()->endOfMonth(),
            };

            if ($end->toDateString() >= $today->toDateString()) {
                break;
            }

            $days[] = $end->toDateString();
            $cursor = $end->copy()->addDay()->startOfDay();
        }

        $days[] = null;

        return $days;
    }

    /**
     * @param  array<int, ?string>  $days
     * @param  array<int, float>  $values
     * @return array<int, array{date: string, value: float}>
     */
    private function points(array $days, array $values): array
    {
        $today = Carbon::today()->toDateString();

        return array_map(fn (?string $day, float $value) => ['date' => $day ?? $today, 'value' => $value], $days, $values);
    }

    /**
     * The number an SMS's {account} and {card} values name when no account in $owners (number => account id) has
     * it, as AccountMatcher::unknownNumber() reads one; null when an account has it, or there's none.
     *
     * @param  array<string, int>  $owners
     */
    private static function unownedNumber(mixed $account, mixed $card, array $owners): ?string
    {
        $data = ['account' => $account, 'card' => $card];

        if (AccountMatcher::ownerOf($data, $owners) !== null) {
            return null;
        }

        return AccountMatcher::digitsOf($account) ?? AccountMatcher::digitsOf($card);
    }

    /**
     * A value of a stored SMS's parsed data ($key is account or card) as text, in SQL that MySQL, MariaDB and
     * SQLite all run; null when the message has none, or its meta isn't JSON. MySQL's JSON_EXTRACT keeps a
     * string's quotes, which JSON_UNQUOTE takes off; SQLite's json_extract gives the text itself.
     */
    private static function smsValue(string $key): string
    {
        $path = "'$.data.{$key}'";

        return DB::connection()->getDriverName() === 'sqlite'
            ? "(CASE WHEN json_valid(sms.meta) THEN json_extract(sms.meta, {$path}) END)"
            : "(CASE WHEN JSON_VALID(sms.meta) THEN JSON_UNQUOTE(JSON_EXTRACT(sms.meta, {$path})) END)";
    }

    /**
     * Digits only, 3 to 6 of them, each number on one account: 422 on numbers otherwise.
     *
     * @param  array<int, string|int>  $numbers
     * @return array<int, string>
     */
    private function checkedNumbers(array $numbers, ?int $accountId = null): array
    {
        $numbers = array_values(array_unique(array_map(fn ($number) => trim((string) $number), $numbers)));

        foreach ($numbers as $number) {
            if (! preg_match('/^\d{' . AccountMatcher::MIN_DIGITS . ',' . AccountMatcher::MAX_DIGITS . '}$/', $number)) {
                throw ValidationException::withMessages(['numbers' => "{$number} isn't a card or account number: 3 to 6 digits, as the SMS shows them."]);
            }
        }

        if ($numbers === []) {
            return [];
        }

        $others = Account::query()->when($accountId !== null, fn (Builder $query) => $query->whereKeyNot($accountId))->get(['id', 'name', 'numbers']);

        foreach ($others as $other) {
            foreach ($numbers as $number) {
                if (in_array($number, array_map('strval', $other->numbers ?? []), true)) {
                    throw ValidationException::withMessages(['numbers' => "{$number} is already on {$other->name}."]);
                }
            }
        }

        return $numbers;
    }

    /**
     * Reads every stored SMS that made a transaction, a chunk at a time, and finds the ones whose numbers point at
     * $numbers (the {account} first, then the {card}, with every other account's numbers in play too, as AccountMatcher
     * reads a new SMS). Returns those without an account (id => the transaction's own stored direction, the migration's
     * guess for an old one), and how many are on another account.
     *
     * @return array{0: array<int, string>, 1: int}
     */
    private function matchPast(array $numbers, ?int $accountId): array
    {
        $numbers = array_values(array_filter(array_map(fn ($number) => trim((string) $number), $numbers), fn ($number) => $number !== ''));

        if ($numbers === []) {
            return [[], 0];
        }

        // B5: an SMS's amount is always written in the main currency; matching one onto an account in another
        // currency would read it in that currency instead and count 3.67x (or whatever the rate is) over
        if ($accountId !== null) {
            $target = Account::query()->find($accountId, ['id', 'currency']);

            if ($target !== null && ! $target->isInMainCurrency()) {
                return [[], 0];
            }
        }

        $owners = [];
        $others = Account::query()->when($accountId !== null, fn (Builder $query) => $query->whereKeyNot($accountId))->get(['id', 'numbers']);
        foreach ($others as $other) {
            foreach ($other->numbers ?? [] as $number) {
                $owners[(string) $number] ??= $other->id;
            }
        }
        foreach ($numbers as $number) {
            $owners[$number] = self::ASKED;
        }

        $unassigned = [];
        $elsewhere = [];

        DB::table('sms')
            ->join('transactions', 'transactions.id', '=', 'sms.transaction_id')
            ->when($accountId !== null, fn ($query) => $query->where(fn ($query) => $query
                ->whereNull('transactions.account_id')
                ->orWhere('transactions.account_id', '!=', $accountId)))
            ->select('sms.id', 'sms.meta', 'transactions.id as transaction_id', 'transactions.account_id', 'transactions.direction')
            ->chunkById(1000, function (Collection $rows) use ($owners, &$unassigned, &$elsewhere) {
                foreach ($rows as $row) {
                    $meta = json_decode((string) $row->meta, true);
                    $data = is_array($meta) ? ($meta['data'] ?? []) : [];

                    if (! is_array($data) || AccountMatcher::ownerOf($data, $owners) !== self::ASKED) {
                        continue;
                    }

                    if ($row->account_id === null) {
                        $unassigned[(int) $row->transaction_id] = $row->direction;
                    } else {
                        $elsewhere[(int) $row->transaction_id] = true;
                    }
                }
            }, 'sms.id', 'id');

        // The migration's backfill could only guess the direction from the brand; one query gives what each
        // template was parsed against (its body, kept in meta) says properly, for the ones still configured
        return [$this->directionsFromSms(array_keys($unassigned)) + $unassigned, count($elsewhere)];
    }

    /**
     * The stored direction under which each of these transactions moves the way its template really says now
     * (SmsTemplates::directionOf on the template body kept in its meta at parse time): id => direction, left out
     * when a transaction has no SMS or its template isn't configured any more, so a caller falls back to the
     * transaction's own stored direction. A refund or its mirror is kept negative by Transaction::shape() with
     * the opposite direction (B5); writing the template's raw direction over that unchanged amount would flip
     * which way it reads (movesIn()), so the template's direction is flipped back too when the stored amount is
     * negative, keeping it equal to what the SMS really said (B1). One query over sms.transaction_id IN $ids,
     * joined to the transactions for their amount (MySQL gives a decimal column back as a string). Shared by
     * matchPast() and TransactionService (update() and changeAccount()), which write it over the stored amount
     * unchanged.
     *
     * @param  array<int, int>  $ids
     * @return array<int, string>
     */
    public function directionsFromSms(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $directions = [];

        DB::table('sms')
            ->join('transactions', 'transactions.id', '=', 'sms.transaction_id')
            ->whereIn('sms.transaction_id', $ids)
            ->select('sms.transaction_id', 'sms.meta', 'transactions.amount')
            ->get()
            ->each(function ($row) use (&$directions) {
                $meta = json_decode((string) $row->meta, true);
                $direction = is_array($meta) ? SmsTemplates::directionOf((string) ($meta['body'] ?? '')) : null;

                if ($direction === null) {
                    return;
                }

                // B1: a refund (or its mirror) is stored with the opposite sign by shape(); flip the template's
                // raw direction here too, so writing it back over that unchanged amount still reads the real way
                $directions[(int) $row->transaction_id] = (float) $row->amount < 0
                    ? ($direction === Transaction::IN ? Transaction::OUT : Transaction::IN)
                    : $direction;
            });

        return $directions;
    }

    // The place of a page's oldest transaction, which the next page starts before: YmdHis-id
    private static function toCursor(Transaction $transaction): string
    {
        return $transaction->created_at->format('YmdHis') . '-' . $transaction->id;
    }

    /**
     * @return ?array{0: string, 1: int}
     */
    private static function fromCursor(?string $cursor): ?array
    {
        if ($cursor === null || ! preg_match('/^(\d{14})-(\d+)$/', $cursor, $parts)) {
            return null;
        }

        return [Carbon::createFromFormat('YmdHis', $parts[1])->format('Y-m-d H:i:s'), (int) $parts[2]];
    }
}
