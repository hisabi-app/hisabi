<?php

namespace App\Domains\Home\Services;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\AccountService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Budget\Services\BudgetService;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Goal\Models\Goal;
use App\Domains\Goal\Services\GoalService;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Domains\Transfer\Services\TransferMatcher;
use App\Domains\Category\Models\Category;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection as SupportCollection;

class HomeService
{
    public const STAGE_NEW = 'new';
    public const STAGE_EARLY = 'early';
    public const STAGE_FULL = 'full';

    public const BUDGET_SUGGESTION = 'budget-suggestion';

    private const RECENT_TRANSACTIONS = 5;

    public function __construct(
        private readonly BudgetService $budgetService,
        private readonly Ledger $ledger,
        private readonly GoalService $goalService,
        private readonly AccountService $accountService,
        private readonly TransferMatcher $transferMatcher,
        private readonly ExchangeRates $rates
    ) {}

    /**
     * How far along the user is, so the app can unfold as data arrives:
     * new (no transactions yet), early (less than a month of them) or full.
     */
    public function getStage(): string
    {
        $firstTransactionDate = $this->budgetService->getFirstTransactionDate();

        return match (true) {
            $firstTransactionDate === null => self::STAGE_NEW,
            $firstTransactionDate->gt(now()->subMonthNoOverflow()) => self::STAGE_EARLY,
            default => self::STAGE_FULL,
        };
    }

    /**
     * What the sidebar and dock need on every page: the stage, the counts of things waiting, the open accounts
     * with their balances and what they add up to (six queries for those, however many accounts), and the account
     * Add by hand starts on ($user's last one, while it's open).
     */
    public function getNavigation(?User $user = null): array
    {
        $sidebar = $this->accountService->sidebar();
        $accounts = $sidebar['accounts'];
        $lastAccountId = $user?->lastAccountId();

        return [
            'stage' => $this->getStage(),
            // Goals live on the Budgets page too
            'has_budgets' => Budget::exists() || Goal::exists(),
            'counts' => [
                'budgets' => $this->budgetService->getCurrent()->filter(fn (Budget $budget) => $budget->needsAttention())->count(),
                'brands' => $this->uncategorizedBrands()->count(),
            ],
            'accounts' => $accounts,
            // The Accounts page's net worth, from the same balances, in the main currency
            'net_worth' => $sidebar['net_worth'],
            // Open accounts only are listed, so a closed or deleted one gives none
            'last_account_id' => $lastAccountId !== null && in_array($lastAccountId, array_column($accounts, 'id'), true) ? $lastAccountId : null,
        ];
    }

    /**
     * Everything the home shows: what needs the user, how the month is going, and where the money went.
     */
    public function getHome(User $user): array
    {
        $now = now();
        $monthStart = $now->copy()->startOfMonth();
        [$lastMonthStart, $sameTimeLastMonth] = $this->sameTimeLastMonth($now);

        $stage = $this->getStage();
        $budgets = $this->budgetService->getCurrent();

        return [
            'stage' => $stage,
            'needs_you' => $this->getNeedsYou($budgets),
            'month' => $this->getMonth($now),
            'insights' => $stage === self::STAGE_FULL ? $this->getInsights($monthStart, $now, $lastMonthStart, $sameTimeLastMonth) : [],
            'budgets' => $budgets,
            // Rings next to the budgets; a goal that's behind stays out of Needs you. Ended and long-reached
            // goals stay off the home (they'd otherwise push running goals out of the limited rings)
            'goals' => $this->goalService->getCurrent(),
            'recent' => $this->recent(),
            'suggestion' => $this->getBudgetSuggestion($user, $monthStart, $now),
        ];
    }

    /**
     * The latest transactions, a transfer as one row (its out-leg), each leg with its transfer loaded.
     */
    private function recent(): SupportCollection
    {
        $recent = Transaction::query()
            ->oneRowPerTransfer()
            ->with(['brand.category', 'account'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::RECENT_TRANSACTIONS)
            ->get();

        Transaction::loadTransfers($recent);

        return $recent;
    }

    /**
     * What's waiting for the user, as Needs you lists it: brands without a category, current budgets over or
     * ahead of pace, SMS that made no transaction, transactions whose brand was deleted, and once an open account
     * exists, card and account numbers SMS name that no account has, transactions on no account (a linked
     * transfer leg included: a pasted card payment can leave its paying side on no account), pairs that look
     * like a transfer and transfer legs still waiting for their other side (TransferMatcher), cards due soon and
     * accounts whose bank says otherwise (AccountService::attention()), and the currencies open accounts use that have
     * no rate at all (left out of net worth until one is typed in Settings).
     * $budgets are the current ones (BudgetService::getCurrent()).
     */
    public function getNeedsYou(SupportCollection $budgets): array
    {
        $openAccounts = Account::query()->open()->get();
        $hasOpenAccount = $openAccounts->isNotEmpty();
        $none = ['count' => 0, 'items' => []];
        $attention = $hasOpenAccount ? $this->accountService->attention($openAccounts) : ['off_by' => [], 'due' => []];

        return [
            'brands' => [
                'count' => $this->uncategorizedBrands()->count(),
                // Enough to assign categories right from the home
                'items' => $this->uncategorizedBrands()
                    ->withCount('transactions')
                    // In the main currency, as every total
                    ->withSum('transactions', 'base_amount')
                    ->latest('id')
                    ->limit(20)
                    ->get(['id', 'name'])
                    ->map(fn (Brand $brand) => [
                        'id' => $brand->id,
                        'name' => $brand->name,
                        'transactions' => $brand->transactions_count,
                        'total' => (float) $brand->transactions_sum_base_amount,
                    ]),
            ],
            'budgets' => $budgets
                ->filter(fn (Budget $budget) => $budget->needsAttention())
                ->map(fn (Budget $budget) => [
                    'id' => $budget->id,
                    'name' => $budget->name,
                    'spent' => (float) $budget->total_transactions_amount,
                    'amount' => (float) $budget->amount,
                    'status' => $budget->status(),
                ])
                ->values(),
            'unparsed_sms' => Sms::query()->whereNull('transaction_id')->count(),
            // Their brand was deleted, so they count in no category until one is picked; a transfer leg has none by design
            'no_brand' => Transaction::query()->whereNull('brand_id')->where('kind', Transaction::STANDARD)->count(),
            // Numbers in SMS no account has: choosing an account adds the number to it and moves their transactions
            'new_numbers' => $hasOpenAccount ? $this->accountService->newNumbers() : $none,
            // Once accounts exist, net worth counts only what's on one. A standard row, or a transfer leg already
            // linked (a one-sided payment can leave its paying side here); a leg still waiting for its other side
            // has no transfers row yet and is asked about through waiting_legs instead, not counted twice
            'no_account' => $hasOpenAccount
                ? Transaction::query()
                    ->whereNull('account_id')
                    ->where(fn (Builder $query) => $query
                        ->where('kind', Transaction::STANDARD)
                        ->orWhereExists(fn (QueryBuilder $transfers) => $transfers
                            ->selectRaw('1')
                            ->from('transfers')
                            ->whereColumn('transfers.out_transaction_id', 'transactions.id')
                            ->orWhereColumn('transfers.in_transaction_id', 'transactions.id')))
                    ->count()
                : 0,
            // "Looks like a transfer": {out, in} pairs of transactions (GetHomeQueryResponse sends them as resources)
            'transfers' => $hasOpenAccount ? $this->transferMatcher->suggestions() : $none,
            // "Where did it go?": legs waiting for their other side more than 4 days
            'waiting_legs' => $hasOpenAccount ? $this->transferMatcher->waitingLegs() : $none,
            // "Travel card due in 4 days": cards whose statement isn't paid yet, the soonest first
            'due_soon' => self::listed(collect($attention['due'])
                ->map(fn (array $due, int $accountId) => [
                    'account' => self::accountSummary($openAccounts->find($accountId)),
                    'amount' => $due['amount'],
                    'on' => $due['on'],
                ])
                ->sortBy([['on', 'asc'], ['amount', 'desc']])),
            // "Everyday is off by 23.40": each account's latest gap with its bank not marked right (last 60 days), newest first
            'off_by' => self::listed(collect($attention['off_by'])
                ->map(fn (array $gap, int $accountId) => [
                    'account' => self::accountSummary($openAccounts->find($accountId)),
                    ...$gap,
                ])
                ->sortBy([['day', 'desc'], ['check_id', 'desc']])),
            // "No rate for KWD": a currency open accounts use with no rate at all, so they're left out of net worth
            // (no query while every one is in the main currency or pegged to it)
            'no_rate' => self::listed(collect($this->rates->withoutRate($openAccounts->pluck('currency')))->sort()->map(fn (string $currency) => ['currency' => $currency])),
        ];
    }

    /**
     * @param  SupportCollection<int, array<string, mixed>>  $items
     * @return array{count: int, items: array<int, array<string, mixed>>}
     */
    private static function listed(SupportCollection $items): array
    {
        return ['count' => $items->count(), 'items' => $items->values()->all()];
    }

    /**
     * The account an item is about; its amounts are in its currency.
     *
     * @return array{id: int, name: string, kind: string, currency: string}
     */
    private static function accountSummary(Account $account): array
    {
        return ['id' => $account->id, 'name' => $account->name, 'kind' => $account->kind, 'currency' => $account->currency];
    }

    /**
     * This month up to $now against the same stretch of last month, with the running totals the month card draws.
     */
    public function getMonth(Carbon $now): array
    {
        $monthStart = $now->copy()->startOfMonth();
        [$lastMonthStart, $sameTimeLastMonth] = $this->sameTimeLastMonth($now);
        $firstTransactionDate = $this->budgetService->getFirstTransactionDate();
        $lastMonthDaily = $this->ledger->runningDaily($lastMonthStart, $lastMonthStart->copy()->endOfMonth());

        return [
            'spent' => $this->ledger->spending([$monthStart, $now]),
            'spent_last_month_to_date' => $this->ledger->spending([$lastMonthStart, $sameTimeLastMonth]),
            // Comparisons only make sense once there's a previous month to compare with
            'has_last_month' => end($lastMonthDaily) > 0,
            // Set while the first month is still being filled in, e.g. "since 8 Nov"
            'started_at' => $firstTransactionDate?->gte($monthStart) ? $firstTransactionDate->format('Y-m-d') : null,
            'daily' => $this->ledger->runningDaily($monthStart, $now),
            'last_month_daily' => $lastMonthDaily,
        ];
    }

    /**
     * A budget's spending in its current window: by brand, and every transaction.
     */
    public function getBudgetDetail(Budget $budget): array
    {
        [$startAt, $endAt] = $budget->currentWindow();
        $categoryIds = $budget->categories()->pluck('categories.id')->all();

        $inWindow = fn (): Builder => $this->ledger->inPeriod($this->ledger->inCategories($categoryIds), $startAt, $endAt);

        return [
            'budget' => $budget,
            'category' => Category::query()->whereIn('id', $categoryIds)->first(['id', 'name', 'color', 'icon']),
            'brands' => $this->ledger->byBrand($inWindow())
                ->with('brand:id,name')
                ->get()
                ->map(fn (Transaction $row) => [
                    'id' => $row->brand_id,
                    'name' => $row->brand?->name,
                    'total' => (float) $row->total,
                    'count' => (int) $row->count,
                ]),
            'transactions' => $inWindow()
                ->with(['brand.category', 'account'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(50)
                ->get(),
        ];
    }

    public function uncategorizedBrands(): Builder
    {
        return Brand::query()->whereNull('category_id')->has('transactions');
    }

    /**
     * The start of last month and the same moment last month, e.g. Mar 31 18:00 → Feb 1 and Feb 28 18:00,
     * so "this month so far" is always compared with the same stretch of last month.
     *
     * @return array{Carbon, Carbon}
     */
    public function sameTimeLastMonth(Carbon $now): array
    {
        $sameTimeLastMonth = $now->copy()->subMonthNoOverflow();

        return [$sameTimeLastMonth->copy()->startOfMonth(), $sameTimeLastMonth];
    }

    /**
     * Up to three things worth knowing about this month, each pointing somewhere to dig in.
     */
    private function getInsights(Carbon $monthStart, Carbon $now, Carbon $lastMonthStart, Carbon $sameTimeLastMonth): array
    {
        $insights = [];

        // Where the money keeps going: the brand with the most spending among those visited more than once,
        // so a single rent payment doesn't hide the day-to-day
        $topBrand = $this->ledger->byBrand($this->ledger->ofType(Category::EXPENSES)->whereBetween('created_at', [$monthStart, $now]))
            ->havingRaw('COUNT(*) > 1')
            ->with('brand.category')
            ->first();

        if ($topBrand) {
            $insights[] = [
                'kind' => 'top_brand',
                'brand' => ['id' => $topBrand->brand_id, 'name' => $topBrand->brand?->name],
                'category' => $this->categorySummary($topBrand->brand?->category),
                'total' => (float) $topBrand->total,
                'count' => (int) $topBrand->count,
            ];
        }

        // The category that grew the most compared with the same point last month
        $thisMonth = $this->expensesByCategory($monthStart, $now);
        $lastMonth = $this->expensesByCategory($lastMonthStart, $sameTimeLastMonth);
        $increase = $thisMonth
            ->map(fn ($total, $categoryId) => $total - ($lastMonth[$categoryId] ?? 0))
            ->filter(fn ($difference) => $difference > 0)
            ->sortDesc();

        if ($lastMonth->isNotEmpty() && $increase->isNotEmpty()) {
            $categoryId = $increase->keys()->first();
            $insights[] = [
                'kind' => 'category_up',
                'category' => $this->categorySummary(Category::find($categoryId)),
                'difference' => round($increase->first(), 2),
                'total' => round($thisMonth[$categoryId], 2),
            ];
        }

        // Money put aside this month: at Savings categories, and moved into savings accounts (net, in the main currency)
        $savedTotal = $this->ledger->putAside(Category::SAVINGS, [$monthStart, $now]);

        if ($savedTotal > 0) {
            $latest = $this->ledger->ofType(Category::SAVINGS)
                ->whereBetween('created_at', [$monthStart, $now])
                ->with('brand.category')
                ->orderByDesc('created_at')
                ->first();
            $moved = $this->ledger->lastMovedInto(Account::SAVINGS, [$monthStart, $now]);
            // Last put aside: the later of the two; account is where, when that was a move into a savings account
            $intoAccount = $moved !== null && ($latest === null || $moved['at'] > $latest->created_at->format('Y-m-d H:i:s'));

            $insights[] = [
                'kind' => 'saved',
                'category' => $this->categorySummary($latest?->brand?->category),
                'account' => $intoAccount ? $moved['account'] : null,
                'total' => $savedTotal,
                'last_at' => $intoAccount ? substr($moved['at'], 0, 10) : $latest?->created_at?->format('Y-m-d'),
            ];
        }

        return $insights;
    }

    /**
     * Suggest a first budget for the category with the most spending this month,
     * unless the user already has budgets or said "Not now" this month.
     */
    private function getBudgetSuggestion(User $user, Carbon $monthStart, Carbon $now): ?array
    {
        if (Budget::exists() || $user->dismissedThisMonth(self::BUDGET_SUGGESTION)) {
            return null;
        }

        $top = $this->expensesByCategory($monthStart, $now)->sortDesc();

        if ($top->isEmpty()) {
            return null;
        }

        return [
            'category' => $this->categorySummary(Category::find($top->keys()->first())),
            'spent' => round($top->first(), 2),
        ];
    }

    /**
     * @return SupportCollection<int, float> category id => total spent
     */
    private function expensesByCategory(Carbon $from, Carbon $to): SupportCollection
    {
        return $this->ledger->byCategory(Category::EXPENSES, [$from, $to])->pluck('total', 'id');
    }

    private function categorySummary(?Category $category): ?array
    {
        return $category ? [
            'id' => $category->id,
            'name' => $category->name,
            'color' => $category->color,
            'icon' => $category->icon,
        ] : null;
    }
}
