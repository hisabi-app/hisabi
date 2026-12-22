<?php

namespace Tests\Feature\Savings;

use App\Domains\Account\Models\Account;
use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\CreateCategory;
use App\Domains\AI\Mcp\Tools\Spending;
use App\Domains\AI\Mcp\Tools\Trend;
use App\Domains\AI\Mcp\Tools\UpdateCategory;
use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Services\TransferService;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\AI\Mcp\ActsAsAnAiApp;
use Tests\TestCase;

/**
 * Once accounts exist, money put aside is a transfer into a savings or investment account: the income split, the
 * home's "You saved" and Ask's saved totals count those transfers (and what's still at Savings and Investment
 * categories), and no new Savings or Investment category is made. Invented accounts and amounts.
 */
class SavingsAsAccountsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->user = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_income_split_counts_money_moved_into_savings_and_investment_accounts(): void
    {
        $everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT, 'currency' => 'AED']);
        $rainy = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS, 'currency' => 'AED']);
        $holiday = Account::factory()->create(['name' => 'Holiday pot', 'kind' => Account::SAVINGS, 'currency' => 'AED']);
        $fund = Account::factory()->create(['name' => 'Index fund', 'kind' => Account::INVESTMENT, 'currency' => 'USD']);
        $hidden = Account::factory()->create(['name' => 'Shared pot', 'kind' => Account::SAVINGS, 'currency' => 'AED', 'exclude_from_totals' => true]);
        $transfers = app(TransferService::class);

        $pay = Brand::factory()->create(['category_id' => Category::factory()->create(['type' => Category::INCOME])->id]);
        $oldSaving = Brand::factory()->create(['category_id' => Category::factory()->create(['type' => Category::SAVINGS])->id]);
        Transaction::query()->create(['amount' => 10000, 'brand_id' => $pay->id, 'created_at' => '2026-11-01 09:00:00', 'account_id' => $everyday->id, 'direction' => Transaction::IN]);
        // Still at a Savings category: counts as before
        Transaction::query()->create(['amount' => 300, 'brand_id' => $oldSaving->id, 'created_at' => '2026-11-02 09:00:00']);

        // 2,000 into Rainy day, 500 back out of it; 1,000 USD bought for 3,672.50
        $transfers->create($everyday->id, $rainy->id, 2000, null, '2026-11-03 09:00:00');
        $transfers->create($rainy->id, $everyday->id, 500, null, '2026-11-20 09:00:00');
        $transfers->create($everyday->id, $fund->id, 3672.5, 1000, '2026-11-10 09:00:00');
        // Between two savings accounts nothing more is saved; a leg still waiting counts
        $transfers->create($rainy->id, $holiday->id, 800, null, '2026-11-12 09:00:00');
        $transfers->addLeg($holiday->id, Transaction::IN, 250, '2026-11-15 09:00:00');
        // Outside the range, or on an account left out of totals
        $transfers->create($everyday->id, $rainy->id, 999, null, '2026-10-31 09:00:00');
        $transfers->create($everyday->id, $hidden->id, 777, null, '2026-11-05 09:00:00');

        $this->actingAs($this->user)
            ->getJson('/api/v1/metrics/income-allocation?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.income', 10000)
            ->assertJsonPath('data.spent', 0)
            // 2,000 − 500 + 250 moved in, and 300 at the category
            ->assertJsonPath('data.saved', 2050)
            ->assertJsonPath('data.invested', 3672.5);
    }

    public function test_the_homes_saved_insight_counts_money_moved_into_savings_accounts(): void
    {
        $everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT, 'currency' => 'AED']);
        $rainy = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS, 'currency' => 'AED']);
        $holiday = Account::factory()->create(['name' => 'Holiday pot', 'kind' => Account::SAVINGS, 'currency' => 'AED']);
        $transfers = app(TransferService::class);
        $oldSaving = Brand::factory()->create(['category_id' => Category::factory()->create(['name' => 'Saving', 'type' => Category::SAVINGS])->id]);

        // Months of history, so the home shows insights
        $pay = Brand::factory()->create(['category_id' => Category::factory()->create(['type' => Category::INCOME])->id]);
        Transaction::query()->create(['amount' => 9000, 'brand_id' => $pay->id, 'created_at' => '2026-09-01 09:00:00', 'account_id' => $everyday->id, 'direction' => Transaction::IN]);

        // Only moves this month: 1,500 into Rainy day, 200 back out, and a move between two savings accounts later
        $transfers->create($everyday->id, $rainy->id, 1500, null, '2026-12-03 09:00:00');
        $transfers->create($rainy->id, $everyday->id, 200, null, '2026-12-08 09:00:00');
        $transfers->create($rainy->id, $holiday->id, 300, null, '2026-12-15 09:00:00');
        $transfers->create($everyday->id, $rainy->id, 999, null, '2026-11-28 09:00:00');

        $saved = collect($this->actingAs($this->user)->getJson('/api/v1/home')->assertOk()->json('data.insights'))->keyBy('kind')['saved'];

        $this->assertEquals(1300, $saved['total']);
        $this->assertSame('2026-12-03', $saved['last_at']);
        $this->assertSame(['id' => $rainy->id, 'name' => 'Rainy day'], $saved['account']);
        $this->assertNull($saved['category']);

        // Put aside at a Savings category later: it adds up, and it's the last one
        Transaction::query()->create(['amount' => 250, 'brand_id' => $oldSaving->id, 'created_at' => '2026-12-10 09:00:00']);
        $saved = collect($this->getJson('/api/v1/home')->assertOk()->json('data.insights'))->keyBy('kind')['saved'];

        $this->assertEquals(1550, $saved['total']);
        $this->assertSame('2026-12-10', $saved['last_at']);
        $this->assertNull($saved['account']);
        $this->assertSame('Saving', $saved['category']['name']);
    }

    public function test_ask_counts_money_moved_into_savings_accounts_as_saved(): void
    {
        $this->connect('Claude');
        $everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT, 'currency' => 'AED']);
        $rainy = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS, 'currency' => 'AED']);
        $oldSaving = Brand::factory()->create(['category_id' => Category::factory()->create(['name' => 'Saving', 'type' => Category::SAVINGS])->id]);
        app(TransferService::class)->create($everyday->id, $rainy->id, 1500, null, '2026-12-03 09:00:00');
        app(TransferService::class)->create($everyday->id, $rainy->id, 400, null, '2026-11-05 09:00:00');
        Transaction::query()->create(['amount' => 250, 'brand_id' => $oldSaving->id, 'created_at' => '2026-12-04 09:00:00']);

        HisabiServer::tool(Spending::class, ['type' => 'savings', 'from' => '2026-12-01', 'to' => '2026-12-20'])
            ->assertOk()
            ->assertStructuredContentPath('total', 1750)
            ->assertStructuredContentPath('previous', 400);

        // The month's running totals, as the kiosk draws them: 1,500 on the 3rd, 250 more on the 4th
        $month = app(LookupService::class)->total(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-20'), 'savings');
        $this->assertSame([0.0, 0.0, 1500.0, 1750.0], array_slice($month['daily'], 0, 4));
        $this->assertEquals(400, end($month['previous_daily']));

        // One category alone stays the category's
        HisabiServer::tool(Spending::class, ['category' => 'Saving', 'from' => '2026-12-01', 'to' => '2026-12-20'])
            ->assertOk()
            ->assertStructuredContentPath('total', 250);
    }

    public function test_ask_trend_agrees_with_spending_after_a_brand_moves_to_an_account(): void
    {
        $this->connect('Claude');
        $everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT, 'currency' => 'AED']);
        $rainy = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS, 'currency' => 'AED']);
        $carFund = Brand::factory()->create(['name' => 'Car Fund', 'category_id' => Category::factory()->create(['name' => 'Saving', 'type' => Category::SAVINGS])->id]);
        foreach (['2026-09-03', '2026-10-03', '2026-11-03'] as $day) {
            Transaction::query()->create(['amount' => 1000, 'brand_id' => $carFund->id, 'created_at' => "$day 09:00:00", 'account_id' => $everyday->id, 'direction' => Transaction::OUT]);
        }

        // Once Car Fund's transactions become transfers into Rainy day, trend's category-only sum used to go quiet while spending still saw them
        DB::transaction(fn () => app(TransferService::class)->moveBrand($carFund->id, $rainy->id, 'untracked'));

        HisabiServer::tool(Spending::class, ['type' => 'savings', 'from' => '2026-09-01', 'to' => '2026-11-30'])
            ->assertOk()->assertStructuredContentPath('total', 3000);
        HisabiServer::tool(Trend::class, ['type' => 'savings', 'from' => '2026-09-01', 'to' => '2026-11-30', 'step' => 'month'])
            ->assertOk()->assertStructuredContentPath('total', 3000);
    }

    public function test_no_new_savings_or_investment_category_once_an_open_account_exists(): void
    {
        $this->actingAs($this->user);
        $category = ['name' => 'Pension', 'type' => Category::SAVINGS, 'color' => 'green', 'icon' => 'wallet'];

        // Before accounts, as ever
        $this->postJson('/api/v1/categories', $category)->assertCreated();

        Account::factory()->create(['name' => 'Old pot', 'kind' => Account::SAVINGS, 'closed_on' => '2026-01-31']);
        $this->postJson('/api/v1/categories', [...$category, 'name' => 'Pension 2'])->assertCreated();

        Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]);
        $this->postJson('/api/v1/categories', [...$category, 'name' => 'Pension 3'])
            ->assertStatus(422)
            ->assertJsonPath('errors.type.0', 'Use a savings or investment account instead.');
        $this->postJson('/api/v1/categories', [...$category, 'name' => 'Stocks', 'type' => Category::INVESTMENT])->assertStatus(422);
        $this->postJson('/api/v1/categories', [...$category, 'name' => 'Pets', 'type' => Category::EXPENSES])->assertCreated();

        // An existing one keeps its type and can still be edited, or become income or expenses, never the other kind
        $pension = Category::query()->where('name', 'Pension')->sole();
        $this->putJson("/api/v1/categories/{$pension->id}", [...$category, 'name' => 'Pension fund'])->assertOk();
        $this->putJson("/api/v1/categories/{$pension->id}", [...$category, 'type' => Category::INVESTMENT])->assertStatus(422)->assertJsonValidationErrors('type');
        $pets = Category::query()->where('name', 'Pets')->sole();
        $this->putJson("/api/v1/categories/{$pets->id}", [...$category, 'name' => 'Pets', 'type' => Category::SAVINGS])->assertStatus(422)->assertJsonValidationErrors('type');
        $this->putJson("/api/v1/categories/{$pension->id}", [...$category, 'type' => Category::EXPENSES])->assertOk();

        $this->assertSame(Category::EXPENSES, $pension->fresh()->type);
        $this->assertSame(Category::EXPENSES, $pets->fresh()->type);
    }

    public function test_ai_apps_make_no_new_savings_or_investment_category_once_an_open_account_exists(): void
    {
        $this->connect('Claude');
        Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]);
        $stocks = Category::factory()->create(['name' => 'Stocks', 'type' => Category::INVESTMENT]);

        HisabiServer::tool(CreateCategory::class, ['name' => 'Pension', 'type' => 'savings'])
            ->assertHasErrors(['Use a savings or investment account instead.']);
        HisabiServer::tool(UpdateCategory::class, ['id' => $stocks->id, 'type' => 'savings'])
            ->assertHasErrors(['this category can become income or expenses only']);
        HisabiServer::tool(UpdateCategory::class, ['id' => $stocks->id, 'name' => 'Shares'])->assertOk();

        $this->assertSame(['Shares', Category::INVESTMENT], [$stocks->fresh()->name, $stocks->fresh()->type]);
        $this->assertNull(Category::query()->where('name', 'Pension')->first());
    }
}
