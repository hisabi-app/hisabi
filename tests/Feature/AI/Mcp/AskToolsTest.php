<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\Balance;
use App\Domains\AI\Mcp\Tools\Breakdown;
use App\Domains\AI\Mcp\Tools\Budgets;
use App\Domains\AI\Mcp\Tools\Spending;
use App\Domains\AI\Mcp\Tools\Transactions;
use App\Domains\AI\Mcp\Tools\Trend;
use App\Domains\AI\Models\McpUser;
use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * The Ask tools an AI app reads Hisabi with: the kiosk's lookups, with the currency on every answer
 * and notes on transactions.
 */
class AskToolsTest extends TestCase
{
    use RefreshDatabase;

    private Category $groceries;
    private Brand $cornerShop;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-17 18:00:00');
        config(['hisabi.currency' => 'AED']);

        Passport::actingAs(McpUser::find(User::factory()->create()->id), ['mcp:read']);

        $this->groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $dining = Category::factory()->create(['name' => 'Dining', 'type' => Category::EXPENSES]);
        $salary = Category::factory()->create(['name' => 'Salary', 'type' => Category::INCOME]);
        $rainyDay = Category::factory()->create(['name' => 'Rainy Day', 'type' => Category::SAVINGS]);

        $this->cornerShop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $this->groceries->id]);
        $freshMarket = Brand::factory()->create(['name' => 'Fresh Market', 'category_id' => $this->groceries->id]);
        $noodleBar = Brand::factory()->create(['name' => 'Noodle Bar', 'category_id' => $dining->id]);
        $payroll = Brand::factory()->create(['name' => 'Payroll', 'category_id' => $salary->id]);
        $savingsAccount = Brand::factory()->create(['name' => 'Savings Account', 'category_id' => $rainyDay->id]);

        // This month
        $this->add($this->cornerShop, 300, '2026-11-02 10:00:00', 'Birthday cake');
        $this->add($this->cornerShop, 200, '2026-11-10 10:00:00');
        $this->add($freshMarket, 100, '2026-11-12 10:00:00');
        $this->add($noodleBar, 50, '2026-11-16 20:00:00');
        $this->add($payroll, 5000, '2026-11-01 09:00:00');
        $this->add($savingsAccount, 500, '2026-11-02 09:00:00');
        // Last month: up to the same point, and after it
        $this->add($this->cornerShop, 400, '2026-10-05 10:00:00');
        $this->add($this->cornerShop, 900, '2026-10-25 10:00:00');
        $this->add($savingsAccount, 1000, '2026-10-01 09:00:00');
        // Its brand was deleted: in no total, and never in the way
        $this->add(null, 999, '2026-11-04 10:00:00', 'Left without a brand');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_spending_is_compared_with_the_same_point_last_month(): void
    {
        HisabiServer::tool(Spending::class, ['from' => '2026-11-01', 'to' => '2026-11-17', 'category' => 'groceries'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'category' => 'Groceries',
                'type' => 'expenses',
                'from' => '2026-11-01',
                'to' => '2026-11-17',
                'total' => 600,
                'previous' => 400,
                'comparison' => '200 more than this time in October',
                'currency' => 'AED',
            ]);
    }

    public function test_spending_leaves_out_a_transaction_without_a_brand(): void
    {
        HisabiServer::tool(Spending::class, ['from' => '2026-11-01', 'to' => '2026-11-30'])
            ->assertOk()
            ->assertStructuredContentPaths(['type' => 'expenses', 'to' => '2026-11-17', 'total' => 650, 'currency' => 'AED']);
    }

    public function test_spending_refuses_dates_it_cannot_read(): void
    {
        HisabiServer::tool(Spending::class, ['from' => '2026/11/01', 'to' => '2026-11-17'])
            ->assertHasErrors(['Dates must be YYYY-MM-DD']);

        HisabiServer::tool(Spending::class, ['from' => '2026-11-31', 'to' => '2026-12-01'])
            ->assertHasErrors(['Dates must be YYYY-MM-DD']);

        HisabiServer::tool(Spending::class, ['from' => '2026-12-01', 'to' => '2026-12-31'])
            ->assertHasErrors(['The first day is after the last one, or in the future.']);
    }

    public function test_an_unknown_category_comes_back_with_the_closest_names(): void
    {
        HisabiServer::tool(Spending::class, ['from' => '2026-11-01', 'to' => '2026-11-17', 'category' => 'Pets'])
            ->assertHasErrors(['No category matches "Pets".', 'The closest:']);
    }

    public function test_breakdown_by_category_is_biggest_first(): void
    {
        HisabiServer::tool(Breakdown::class, ['from' => '2026-11-01', 'to' => '2026-11-17', 'by' => 'category'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'by' => 'category',
                'type' => 'expenses',
                'rows' => [['name' => 'Groceries', 'total' => 600, 'count' => 3], ['name' => 'Dining', 'total' => 50, 'count' => 1]],
                'currency' => 'AED',
            ]);
    }

    public function test_breakdown_by_brand_inside_a_category(): void
    {
        HisabiServer::tool(Breakdown::class, ['from' => '2026-11-01', 'to' => '2026-11-17', 'by' => 'brand', 'category' => 'Groceries'])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['name' => 'Corner Shop', 'total' => 500, 'count' => 2], ['name' => 'Fresh Market', 'total' => 100, 'count' => 1]]);
    }

    public function test_breakdown_refuses_an_unknown_grouping(): void
    {
        HisabiServer::tool(Breakdown::class, ['from' => '2026-11-01', 'to' => '2026-11-17', 'by' => 'merchant'])
            ->assertHasErrors(['By is category or brand.']);
    }

    public function test_a_breakdown_row_without_a_brand_says_so(): void
    {
        $this->partialMock(LookupService::class, fn ($mock) => $mock->shouldReceive('breakdown')
            ->andReturn(collect([['name' => null, 'total' => 999.0, 'count' => 1, 'color' => null, 'icon' => null]])));

        HisabiServer::tool(Breakdown::class, ['from' => '2026-11-01', 'to' => '2026-11-17', 'by' => 'brand'])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['name' => 'No brand', 'total' => 999, 'count' => 1]]);
    }

    public function test_trend_by_month(): void
    {
        HisabiServer::tool(Trend::class, ['from' => '2026-09-01', 'to' => '2026-11-17', 'step' => 'month'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'step' => 'month',
                'total' => 1950,
                'points' => [
                    ['from' => '2026-09-01', 'to' => '2026-09-30', 'total' => 0],
                    ['from' => '2026-10-01', 'to' => '2026-10-31', 'total' => 1300],
                    ['from' => '2026-11-01', 'to' => '2026-11-17', 'total' => 650],
                ],
                'currency' => 'AED',
            ]);
    }

    public function test_trend_refuses_more_points_than_it_draws(): void
    {
        HisabiServer::tool(Trend::class, ['from' => '2026-09-01', 'to' => '2026-11-17', 'step' => 'day'])
            ->assertHasErrors(["That's more than 36 points by day"]);

        HisabiServer::tool(Trend::class, ['from' => '2026-09-01', 'to' => '2026-11-17', 'step' => 'year'])
            ->assertHasErrors(['The step is day, week or month.']);
    }

    public function test_balance_of_savings_with_its_month_ends(): void
    {
        HisabiServer::tool(Balance::class, ['kind' => 'savings'])
            ->assertOk()
            ->assertStructuredContentCount(12, 'month_ends')
            ->assertStructuredContentPaths([
                'kind' => 'savings',
                'from' => 'categories',
                'balance' => 1500,
                'change_this_month' => '500 more than at the start of November',
                'month_ends.10' => ['month' => '2026-10', 'balance' => 1000],
                'month_ends.11' => ['month' => '2026-11', 'balance' => 1500],
                'currency' => 'AED',
            ]);
    }

    public function test_net_worth_leaves_out_a_transaction_without_a_brand(): void
    {
        // 5000 income, less 650 + 400 + 900 spent
        HisabiServer::tool(Balance::class, [])
            ->assertOk()
            ->assertStructuredContentPaths(['kind' => 'net_worth', 'from' => 'categories', 'balance' => 3050]);
    }

    public function test_balance_comes_from_the_accounts_once_one_counts(): void
    {
        $account = Account::factory()->create(['kind' => Account::CURRENT]);
        BalanceCheck::create(['account_id' => $account->id, 'at' => '2026-11-01 23:59:59', 'balance' => 2000, 'source' => BalanceCheck::TYPED]);

        HisabiServer::tool(Balance::class, [])
            ->assertOk()
            ->assertStructuredContentPaths(['kind' => 'net_worth', 'from' => 'accounts', 'balance' => 2000]);
    }

    public function test_balance_refuses_an_unknown_kind_or_brand(): void
    {
        HisabiServer::tool(Balance::class, ['kind' => 'gold'])
            ->assertHasErrors(['The kind is one of net_worth, cash, savings, investment.']);

        HisabiServer::tool(Balance::class, ['brand' => 'Bakery'])
            ->assertHasErrors(['No brand matches "Bakery".']);
    }

    public function test_budgets_say_their_status_in_words(): void
    {
        $food = $this->budget('Food', 500, $this->groceries);
        $eatingOut = $this->budget('Eating out', 200, Category::where('name', 'Dining')->first());

        HisabiServer::tool(Budgets::class, [])
            ->assertOk()
            ->assertStructuredContentPath('budgets', [
                [
                    'id' => $food->id, 'name' => 'Food', 'period' => 'monthly', 'limit' => 500, 'spent' => 600, 'remaining' => -100,
                    'status' => 'Over by 100', 'from' => '2026-11-01', 'to' => '2026-11-30', 'categories' => ['Groceries'],
                ],
                [
                    'id' => $eatingOut->id, 'name' => 'Eating out', 'period' => 'monthly', 'limit' => 200, 'spent' => 50, 'remaining' => 150,
                    'status' => 'On track', 'from' => '2026-11-01', 'to' => '2026-11-30', 'categories' => ['Dining'],
                ],
            ])
            ->assertStructuredContentPath('currency', 'AED');

        HisabiServer::tool(Budgets::class, ['name' => 'eating'])
            ->assertOk()
            ->assertStructuredContentCount(1, 'budgets')
            ->assertStructuredContentPath('budgets.0.name', 'Eating out');
    }

    public function test_an_unknown_budget_comes_back_with_the_current_ones(): void
    {
        $this->budget('Food', 500, $this->groceries);

        HisabiServer::tool(Budgets::class, ['name' => 'Travel'])
            ->assertHasErrors(['No current budget matches "Travel". The current budgets: Food.']);
    }

    public function test_transactions_come_with_their_notes(): void
    {
        HisabiServer::tool(Transactions::class, ['from' => '2026-11-01', 'to' => '2026-11-17', 'sort' => 'largest', 'limit' => 2])
            ->assertOk()
            ->assertStructuredContentPaths([
                'type' => 'expenses',
                // The one without a brand is in no kind of money, so neither listed nor counted
                'count' => 4,
                'total' => 650,
                'transactions.0.brand' => 'Corner Shop',
                'transactions.0.amount' => 300,
                'transactions.0.date' => '2026-11-02',
                'transactions.0.note' => 'Birthday cake',
                'transactions.1.note' => null,
                'currency' => 'AED',
            ])
            ->assertStructuredContentCount(2, 'transactions');
    }

    public function test_the_latest_transactions_of_a_brand(): void
    {
        HisabiServer::tool(Transactions::class, ['from' => '2026-10-01', 'to' => '2026-11-17', 'brand' => 'corner shop'])
            ->assertOk()
            ->assertStructuredContentPaths(['brand' => 'Corner Shop', 'category' => 'Groceries', 'count' => 4, 'total' => 1800])
            ->assertStructuredContentPath('transactions', fn (array $rows) => array_column($rows, 'amount') === [200, 300, 900, 400]);
    }

    public function test_a_transaction_without_a_brand_shows_no_brand(): void
    {
        $orphan = Transaction::query()->whereNull('brand_id')->first();
        $this->partialMock(LookupService::class, fn ($mock) => $mock->shouldReceive('transactionList')->andReturn([
            'count' => 1,
            'total' => 999.0,
            'rows' => collect([['id' => $orphan->id, 'brand' => null, 'amount' => 999.0, 'date' => '2026-11-04', 'color' => null, 'icon' => null, 'account' => null, 'direction' => 'out']]),
        ]));

        HisabiServer::tool(Transactions::class, ['from' => '2026-11-01', 'to' => '2026-11-17'])
            ->assertOk()
            ->assertStructuredContentPath('transactions', [['id' => $orphan->id, 'date' => '2026-11-04', 'brand' => 'No brand', 'amount' => 999, 'account' => null, 'direction' => 'out', 'note' => 'Left without a brand']]);
    }

    public function test_transactions_refuse_too_many_rows(): void
    {
        HisabiServer::tool(Transactions::class, ['from' => '2026-11-01', 'to' => '2026-11-17', 'limit' => 500])
            ->assertHasErrors(['limit']);
    }

    public function test_a_catch_all_brand_is_matched_within_the_category_asked_for(): void
    {
        Carbon::setTestNow('2026-12-20 18:00:00');

        $transport = Category::factory()->create(['name' => 'Transport', 'type' => Category::EXPENSES]);
        // Groceries' "Others" is older, so a plain brand-matcher tie would pick it over Transport's
        $groceriesOthers = Brand::factory()->create(['name' => 'Others', 'category_id' => $this->groceries->id]);
        $transportOthers = Brand::factory()->create(['name' => 'Others', 'category_id' => $transport->id]);
        $this->add($groceriesOthers, 80, '2026-12-05 10:00:00');
        $this->add($transportOthers, 240, '2026-12-10 10:00:00');

        HisabiServer::tool(Spending::class, ['from' => '2026-12-01', 'to' => '2026-12-20', 'category' => 'Transport', 'brand' => 'Others'])
            ->assertOk()
            ->assertStructuredContentPaths(['category' => 'Transport', 'brand' => 'Others', 'type' => 'expenses', 'total' => 240]);

        HisabiServer::tool(Transactions::class, ['from' => '2026-12-01', 'to' => '2026-12-20', 'category' => 'Transport', 'brand' => 'Others'])
            ->assertOk()
            ->assertStructuredContentPaths(['category' => 'Transport', 'brand' => 'Others', 'count' => 1, 'total' => 240]);

        HisabiServer::tool(Balance::class, ['category' => 'Transport', 'brand' => 'Others'])
            ->assertOk()
            ->assertStructuredContentPaths(['category' => 'Transport', 'brand' => 'Others', 'balance' => 240]);

        // Without a category, the brand matcher's tie-break still picks the oldest "Others" (Groceries'), labelled with its own category
        HisabiServer::tool(Spending::class, ['from' => '2026-12-01', 'to' => '2026-12-20', 'brand' => 'Others'])
            ->assertOk()
            ->assertStructuredContentPaths(['category' => 'Groceries', 'brand' => 'Others', 'type' => 'expenses', 'total' => 80]);
    }

    private function add(?Brand $brand, float $amount, string $date, ?string $note = null): void
    {
        Transaction::factory()->create(['brand_id' => $brand?->id, 'amount' => $amount, 'created_at' => $date, 'note' => $note]);
    }

    private function budget(string $name, float $amount, Category $category): Budget
    {
        $budget = Budget::factory()->create([
            'name' => $name,
            'amount' => $amount,
            'reoccurrence' => Budget::MONTHLY,
            'period' => 1,
            'saving' => false,
            'start_at' => '2026-11-01 00:00:00',
            'end_at' => null,
        ]);
        $budget->categories()->attach($category);

        return $budget;
    }
}
