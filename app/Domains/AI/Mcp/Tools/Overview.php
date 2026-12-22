<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Concerns\DescribesBudgets;
use App\Domains\AI\Services\LookupService;
use App\Domains\Budget\Models\Budget;
use App\Domains\Budget\Services\BudgetService;
use App\Domains\Category\Models\Category;
use App\Domains\Home\Services\HomeService;
use App\Domains\Transaction\Services\Ledger;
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
    . 'budgets over or ahead of pace, with their status in words, card and account numbers SMS name that no account has (with how many '
    . 'transactions each, and the latest one\'s brand and day; update_account with add_numbers gives one its account), transactions on no '
    . 'account (find_transactions with the account "none" lists them; both only once an account exists), transactions whose brand was '
    . 'deleted ("No brand"), and SMS Hisabi couldn\'t read (list_sms shows them). stage: new (nothing recorded yet), early (less than a '
    . 'month of it) or full.'
)]
#[IsReadOnly]
class Overview extends AskTool
{
    use DescribesBudgets;

    // Brand names (and new numbers) listed with their count; Home shows three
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
     * Needs you in the home's order, each only when there's something: brands, budgets, new numbers, no account,
     * no brand, SMS.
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
            $needsYou['no_account'] > 0 ? ['kind' => 'transactions_without_account', 'count' => $needsYou['no_account']] : null,
            $needsYou['no_brand'] > 0 ? ['kind' => 'transactions_without_brand', 'count' => $needsYou['no_brand']] : null,
            $needsYou['unparsed_sms'] > 0 ? ['kind' => 'sms_not_read', 'count' => $needsYou['unparsed_sms']] : null,
        ]));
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
