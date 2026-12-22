<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Concerns\DescribesBudgets;
use App\Domains\AI\Services\LookupService;
use App\Domains\Budget\Models\Budget;
use App\Domains\Budget\Services\BudgetService;
use App\Domains\Category\Models\Category;
use App\Domains\Home\Services\HomeService;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Http\Resources\TransferSummary;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('overview')]
#[Title('How the month is going')]
#[Description(
    'What Hisabi\'s home shows, a good first call ("how am I doing?"). The month: spending so far against the same point '
    . 'last month (with the comparison in words, once there\'s a last month to compare with), and income so far. '
    . 'needs_you: what\'s waiting for the owner, only what\'s there (empty when nothing is): brands without a category, with the '
    . 'latest few names (their transactions count in no total until they have one; list_brands with uncategorized lists them all), '
    . 'budgets over or ahead of pace, with their status in words, cards whose payment is due within 5 days (cards_due: what\'s left '
    . 'of the statement to pay and the day), accounts whose bank said a different balance than Hisabi adds up to in the last 60 days '
    . '(accounts_off: each account\'s latest, with the day, the bank\'s and Hisabi\'s balance and bank minus Hisabi; a transaction is '
    . 'likely missing or extra around that day), card and account numbers SMS name that no account has (with how many '
    . 'transactions each, and the latest one\'s brand and day; update_account with add_numbers gives one its account), pairs that look '
    . 'like a transfer between the owner\'s accounts (money out on one and the same money in on another within 4 days, the newest few '
    . 'with their ids: link_transfer links a pair, dismiss_transfer says it isn\'t one), sides of transfers still waiting for their '
    . 'other side after 4 days (waiting_legs, the newest few: settle_transfer says where each went), transactions on no account '
    . '(find_transactions with the account "none" lists them; these four only once an account exists), transactions whose brand was '
    . 'deleted ("No brand"), SMS Hisabi couldn\'t read (list_sms shows them), and currencies accounts are in that have no exchange '
    . 'rate at all (currencies_without_rate: those accounts are left out of net worth until the owner types a rate in Settings). '
    . 'stage: new (nothing recorded yet), early (less than a '
    . 'month of it) or full.'
)]
#[IsReadOnly]
class Overview extends AskTool
{
    use DescribesBudgets;

    // Brand names (new numbers, transfer pairs and waiting legs) listed with their count; Home shows three
    private const NAMES = 5;

    public function __construct(
        LookupService $lookup,
        private readonly HomeService $home,
        private readonly BudgetService $budgets,
        private readonly Ledger $ledger,
    ) {
        parent::__construct($lookup);
    }

    public function handle(Request $request): ResponseFactory
    {
        $now = now();
        $monthStart = $now->copy()->startOfMonth();
        [$lastMonthStart, $sameTimeLastMonth] = $this->home->sameTimeLastMonth($now);

        // Home's own figures, read by its own methods, so the two can't disagree
        $current = $this->budgets->getCurrent();
        $needsYou = $this->home->getNeedsYou($current);
        $month = $this->home->getMonth($now);
        $spent = round($month['spent'], 2);
        $lastMonth = round($month['spent_last_month_to_date'], 2);

        return $this->answer([
            'stage' => $this->home->getStage(),
            'month' => [
                'from' => $monthStart->format('Y-m-d'),
                'to' => $now->format('Y-m-d'),
                'spent' => $spent,
                'income' => round($this->ledger->total(Category::INCOME, [$monthStart, $now]), 2),
                // Like the home's month card: no comparison until last month had spending
                'last_month_to_date' => $month['has_last_month'] ? [
                    'from' => $lastMonthStart->format('Y-m-d'),
                    'to' => $sameTimeLastMonth->format('Y-m-d'),
                    'spent' => $lastMonth,
                ] : null,
                'comparison' => $month['has_last_month'] ? $this->compare($spent, $lastMonth, $lastMonthStart->format('F')) : null,
                // The first day anything was recorded, while that's this month
                'started_at' => $month['started_at'],
            ],
            'needs_you' => $this->needsYou($needsYou, $current),
        ]);
    }

    /**
     * Needs you, each only when there's something: brands, budgets, cards due, accounts off, new numbers, transfers that
     * look like one, legs waiting for their other side, no account, no brand, SMS.
     *
     * @param  array<string, mixed>  $needsYou  HomeService::getNeedsYou()
     * @param  Collection<int, Budget>  $current  the current budgets, categories loaded
     * @return array<int, array<string, mixed>>
     */
    private function needsYou(array $needsYou, Collection $current): array
    {
        $budgetIds = collect($needsYou['budgets'])->pluck('id')->all();
        $budgets = $current->filter(fn (Budget $budget) => in_array($budget->id, $budgetIds, true))->values();

        return array_values(array_filter([
            $needsYou['brands']['count'] > 0 ? [
                'kind' => 'brands_without_category',
                'count' => $needsYou['brands']['count'],
                // The latest ones, as the home lists them
                'names' => $needsYou['brands']['items']->take(self::NAMES)->pluck('name')->all(),
            ] : null,
            $budgets->isNotEmpty() ? [
                'kind' => 'budgets',
                'count' => $budgets->count(),
                'budgets' => $budgets->map(fn (Budget $budget) => self::budgetRow($budget))->all(),
            ] : null,
            $needsYou['due_soon']['count'] > 0 ? [
                'kind' => 'cards_due',
                'count' => $needsYou['due_soon']['count'],
                // Names and amounts only, never the card's numbers
                'cards' => array_map(fn (array $due) => [
                    'account' => $due['account']['name'],
                    'amount' => $due['amount'],
                    'due_on' => $due['on'],
                ], array_slice($needsYou['due_soon']['items'], 0, self::NAMES)),
            ] : null,
            $needsYou['off_by']['count'] > 0 ? [
                'kind' => 'accounts_off',
                'count' => $needsYou['off_by']['count'],
                'accounts' => array_map(fn (array $gap) => [
                    'account' => $gap['account']['name'],
                    'day' => $gap['day'],
                    // As the bank shows it: held, or owed for a card
                    'bank' => $gap['bank'],
                    'hisabi' => $gap['app'],
                    'difference' => $gap['difference'],
                ], array_slice($needsYou['off_by']['items'], 0, self::NAMES)),
            ] : null,
            $needsYou['new_numbers']['count'] > 0 ? [
                'kind' => 'new_numbers',
                'count' => $needsYou['new_numbers']['count'],
                'numbers' => array_map(fn (array $item) => [
                    'number' => $item['number'],
                    'transactions' => $item['transactions'],
                    'latest_brand' => $item['brand'],
                    'latest_date' => $item['created_at'],
                ], array_slice($needsYou['new_numbers']['items'], 0, self::NAMES)),
            ] : null,
            $needsYou['transfers']['count'] > 0 ? [
                'kind' => 'transfers',
                'count' => $needsYou['transfers']['count'],
                // The newest, each the money out and the same money in on another account
                'pairs' => array_map(fn (array $pair) => [
                    'out' => $this->side($pair['out']),
                    'in' => $this->side($pair['in']),
                ], array_slice($needsYou['transfers']['items'], 0, self::NAMES)),
            ] : null,
            $needsYou['waiting_legs']['count'] > 0 ? [
                'kind' => 'waiting_legs',
                'count' => $needsYou['waiting_legs']['count'],
                'legs' => collect($needsYou['waiting_legs']['items'])->take(self::NAMES)->map(fn (Transaction $leg) => [
                    'id' => $leg->id,
                    'date' => $leg->created_at->format('Y-m-d'),
                    'amount' => (float) $leg->amount,
                    'direction' => $leg->direction,
                    'account' => $leg->account?->name,
                ])->values()->all(),
            ] : null,
            $needsYou['no_account'] > 0 ? ['kind' => 'transactions_without_account', 'count' => $needsYou['no_account']] : null,
            $needsYou['no_brand'] > 0 ? ['kind' => 'transactions_without_brand', 'count' => $needsYou['no_brand']] : null,
            $needsYou['unparsed_sms'] > 0 ? ['kind' => 'sms_not_read', 'count' => $needsYou['unparsed_sms']] : null,
            $needsYou['no_rate']['count'] > 0 ? [
                'kind' => 'currencies_without_rate',
                'count' => $needsYou['no_rate']['count'],
                'currencies' => array_column($needsYou['no_rate']['items'], 'currency'),
            ] : null,
        ]));
    }

    /**
     * One side of a pair that looks like a transfer: what it is and where, by the account's name (never its numbers).
     *
     * @return array{id: int, date: string, amount: float, brand: string, account: ?string}
     */
    private function side(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'date' => $transaction->created_at->format('Y-m-d'),
            // The money's size: a refund stored negative still moved this much
            'amount' => abs((float) $transaction->amount),
            'brand' => $transaction->isLeg() ? TransferSummary::TRANSFER : ($transaction->brand?->name ?? self::NO_BRAND),
            'account' => $transaction->account?->name,
        ];
    }

    // The home's words for it, with the month named: "235 more than this time in November"
    private function compare(float $spent, float $lastMonth, string $monthName): string
    {
        $difference = round($spent - $lastMonth);

        return $this->lookup->describe([
            'difference' => abs($difference),
            'direction' => $difference == 0 ? 'same' : ($difference < 0 ? 'less' : 'more'),
            'label' => "than this time in {$monthName}",
        ]);
    }
}
