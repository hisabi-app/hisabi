<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\Overview;
use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Category\Models\Category;
use App\Domains\Home\Services\HomeService;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * overview: what Hisabi's home says, read by the home's own methods, so an AI app and the home never disagree.
 */
class OverviewTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Category $groceries;
    private Brand $cornerShop;
    private Brand $payroll;

    protected function setUp(): void
    {
        parent::setUp();
        // The last day of a month, so the same point last month is cut short at February's end
        Carbon::setTestNow('2026-03-31 18:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->connect('Claude', ['mcp:read']);

        $this->groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $salary = Category::factory()->create(['name' => 'Salary', 'type' => Category::INCOME]);
        $rainyDay = Category::factory()->create(['name' => 'Rainy Day', 'type' => Category::SAVINGS]);

        $this->cornerShop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $this->groceries->id]);
        $this->payroll = Brand::factory()->create(['name' => 'Payroll', 'category_id' => $salary->id]);
        $savingsAccount = Brand::factory()->create(['name' => 'Savings Account', 'category_id' => $rainyDay->id]);

        // This month: an SMS without a time on the 1st counts
        $this->add($this->cornerShop, 120.50, '2026-03-01 00:00:00');
        $this->add($this->cornerShop, 79.50, '2026-03-31 17:00:00');
        $this->add($this->payroll, 5000, '2026-03-01 09:00:00');
        // Put aside: neither spending nor income
        $this->add($savingsAccount, 700, '2026-03-05 09:00:00');
        // Last month, up to the same point (28 Feb 18:00), and after it
        $this->add($this->cornerShop, 150, '2026-02-01 00:00:00');
        $this->add($this->cornerShop, 30, '2026-02-28 17:00:00');
        $this->add($this->cornerShop, 50, '2026-02-28 18:30:00');
        // The month before: in neither
        $this->add($this->cornerShop, 400, '2026-01-31 23:59:59');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_month_is_compared_with_the_same_point_last_month(): void
    {
        // Later today: not spent yet, as on the home
        $this->add($this->cornerShop, 999, '2026-03-31 19:00:00');

        HisabiServer::tool(Overview::class, [])
            ->assertOk()
            ->assertStructuredContentPaths([
                'stage' => 'full',
                'month' => [
                    'from' => '2026-03-01',
                    'to' => '2026-03-31',
                    'spent' => 200,
                    'income' => 5000,
                    'last_month_to_date' => ['from' => '2026-02-01', 'to' => '2026-02-28', 'spent' => 180],
                    'comparison' => '20 more than this time in February',
                    'started_at' => null,
                ],
                'needs_you' => [],
                'currency' => 'AED',
            ]);
    }

    public function test_its_figures_are_the_homes_for_the_same_data(): void
    {
        // Its brand was deleted: in no total, and in Needs you on both
        $this->add(null, 333, '2026-03-10 10:00:00');
        $budget = Budget::factory()->create(['name' => 'Food', 'amount' => 150, 'reoccurrence' => Budget::MONTHLY, 'period' => 1, 'start_at' => '2026-01-01']);
        $budget->categories()->attach($this->groceries);

        $overview = $this->overview();
        $home = app(HomeService::class)->getHome($this->owner);

        $this->assertSame($home['stage'], $overview['stage']);
        $this->assertSame(round($home['month']['spent'], 2), (float) $overview['month']['spent']);
        $this->assertSame(round($home['month']['spent_last_month_to_date'], 2), (float) $overview['month']['last_month_to_date']['spent']);
        $this->assertSame($home['month']['started_at'], $overview['month']['started_at']);
        $this->assertSame([
            ['kind' => 'budgets', 'count' => 1],
            ['kind' => 'transactions_without_brand', 'count' => $home['needs_you']['no_brand']],
        ], array_map(fn (array $item) => ['kind' => $item['kind'], 'count' => $item['count']], $overview['needs_you']));
        $this->assertSame($home['needs_you']['budgets'][0]['id'], $overview['needs_you'][0]['budgets'][0]['id']);
        $this->assertSame((float) $home['needs_you']['budgets'][0]['spent'], (float) $overview['needs_you'][0]['budgets'][0]['spent']);

        // And what /api/v1/home sends the app
        $this->actingAs($this->owner, 'web')
            ->getJson('/api/v1/home')
            ->assertOk()
            ->assertJsonPath('data.stage', $overview['stage'])
            ->assertJsonPath('data.month.spent', fn ($spent) => round((float) $spent, 2) === (float) $overview['month']['spent'])
            ->assertJsonPath('data.month.spent_last_month_to_date', fn ($spent) => round((float) $spent, 2) === (float) $overview['month']['last_month_to_date']['spent'])
            ->assertJsonPath('data.needs_you.no_brand', 1)
            ->assertJsonPath('data.needs_you.budgets.0.status', 'over');

        $this->assertSame('Over by 50', $overview['needs_you'][0]['budgets'][0]['status']);
    }

    public function test_the_first_month_says_when_it_started_and_compares_with_nothing(): void
    {
        Transaction::query()->where('created_at', '<', '2026-03-01')->delete();

        HisabiServer::tool(Overview::class, [])
            ->assertOk()
            ->assertStructuredContentPaths([
                'stage' => 'early',
                'month' => [
                    'from' => '2026-03-01',
                    'to' => '2026-03-31',
                    'spent' => 200,
                    'income' => 5000,
                    'last_month_to_date' => null,
                    'comparison' => null,
                    'started_at' => '2026-03-01',
                ],
            ]);

        $this->assertSame('2026-03-01', app(HomeService::class)->getHome($this->owner)['month']['started_at']);
    }

    public function test_the_comparison_says_less_or_the_same(): void
    {
        $this->add($this->cornerShop, 40, '2026-02-15 10:00:00');
        $this->assertSame('20 less than this time in February', $this->overview()['month']['comparison']);

        $this->add($this->cornerShop, 19.6, '2026-03-15 10:00:00');
        $this->assertSame('the same as this time in February', $this->overview()['month']['comparison']);
    }

    public function test_a_new_owner_has_nothing_yet(): void
    {
        Transaction::query()->delete();

        HisabiServer::tool(Overview::class, [])
            ->assertOk()
            ->assertStructuredContentPaths([
                'stage' => 'new',
                'month' => ['from' => '2026-03-01', 'to' => '2026-03-31', 'spent' => 0, 'income' => 0, 'last_month_to_date' => null, 'comparison' => null, 'started_at' => null],
                'needs_you' => [],
            ]);
    }

    public function test_needs_you_items_come_and_go_with_the_data(): void
    {
        $this->assertSame([], $this->overview()['needs_you']);

        $newMerchant = Brand::factory()->create(['name' => 'NEW MERCHANT 42', 'category_id' => null]);
        $this->add($newMerchant, 25, '2026-03-20 10:00:00');
        foreach (['FRESH STALL 1', 'FRESH STALL 2', 'FRESH STALL 3', 'FRESH STALL 4', 'FRESH STALL 5'] as $name) {
            $this->add(Brand::factory()->create(['name' => $name, 'category_id' => null]), 5, '2026-03-21 10:00:00');
        }
        // Without a transaction it isn't waiting for anything
        Brand::factory()->create(['name' => 'UNUSED MERCHANT', 'category_id' => null]);

        $over = Budget::factory()->create(['name' => 'Food', 'amount' => 150, 'reoccurrence' => Budget::MONTHLY, 'period' => 1, 'start_at' => '2026-01-01']);
        $over->categories()->attach($this->groceries);
        // 830 of 2,000 a quarter of the way into the year
        $ahead = Budget::factory()->create(['name' => 'Groceries this year', 'amount' => 2000, 'reoccurrence' => Budget::YEARLY, 'period' => 1, 'start_at' => '2026-01-01']);
        $ahead->categories()->attach($this->groceries);
        $fine = Budget::factory()->create(['name' => 'Plenty', 'amount' => 9000, 'reoccurrence' => Budget::MONTHLY, 'period' => 1, 'start_at' => '2026-01-01']);
        $fine->categories()->attach($this->groceries);

        $noBrand = $this->add(null, 333, '2026-03-10 10:00:00');
        $unread = Sms::factory()->create(['body' => 'Your one-time code is 123456', 'transaction_id' => null]);
        Sms::factory()->create(['body' => 'Purchase of AED 79.50 at CORNER SHOP', 'transaction_id' => Transaction::query()->value('id')]);

        $needsYou = $this->overview()['needs_you'];
        $home = app(HomeService::class)->getHome($this->owner)['needs_you'];

        $this->assertSame(['brands_without_category', 'budgets', 'transactions_without_brand', 'sms_not_read'], array_column($needsYou, 'kind'));
        // The count of all, the latest few by name
        $this->assertSame(6, $needsYou[0]['count']);
        $this->assertSame($home['brands']['count'], $needsYou[0]['count']);
        $this->assertSame(['FRESH STALL 5', 'FRESH STALL 4', 'FRESH STALL 3', 'FRESH STALL 2', 'FRESH STALL 1'], $needsYou[0]['names']);
        $this->assertSame(2, $needsYou[1]['count']);
        $this->assertSame(['Food', 'Groceries this year'], array_column($needsYou[1]['budgets'], 'name'));
        $this->assertSame(['Over by 50', 'Ahead of pace'], array_column($needsYou[1]['budgets'], 'status'));
        $this->assertSame(array_column($home['budgets']->all(), 'id'), array_column($needsYou[1]['budgets'], 'id'));
        $this->assertSame(['kind' => 'transactions_without_brand', 'count' => 1], $needsYou[2]);
        $this->assertSame(['kind' => 'sms_not_read', 'count' => 1], $needsYou[3]);
        $this->assertSame($home['unparsed_sms'], $needsYou[3]['count']);

        // Sorted out, one by one
        Brand::query()->whereNull('category_id')->update(['category_id' => $this->groceries->id]);
        $this->assertSame(['budgets', 'transactions_without_brand', 'sms_not_read'], array_column($this->overview()['needs_you'], 'kind'));

        $over->update(['amount' => 5000]);
        $ahead->update(['amount' => 9000]);
        $this->assertSame(['transactions_without_brand', 'sms_not_read'], array_column($this->overview()['needs_you'], 'kind'));

        $noBrand->update(['brand_id' => $this->cornerShop->id]);
        $this->assertSame(['sms_not_read'], array_column($this->overview()['needs_you'], 'kind'));

        $unread->delete();
        $this->assertSame([], $this->overview()['needs_you']);
    }

    public function test_needs_you_lists_cards_due_and_accounts_whose_bank_says_otherwise(): void
    {
        $everyday = Account::factory()->create(['name' => 'Everyday', 'numbers' => ['4821']]);
        BalanceCheck::create(['account_id' => $everyday->id, 'at' => '2026-03-01 23:59:59', 'balance' => 1000, 'source' => BalanceCheck::TYPED]);
        $spent = Transaction::factory()->create(['brand_id' => $this->cornerShop->id, 'amount' => 100, 'account_id' => $everyday->id, 'created_at' => '2026-03-20 10:00:00']);
        BalanceCheck::create(['account_id' => $everyday->id, 'at' => '2026-03-20 10:00:00', 'transaction_id' => $spent->id, 'balance' => 876.6, 'source' => BalanceCheck::SMS]);
        $card = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD, 'numbers' => ['9048'], 'statement_day' => 10, 'due_day' => 2]);
        Transaction::factory()->create(['brand_id' => $this->cornerShop->id, 'amount' => 2960, 'account_id' => $card->id, 'created_at' => '2026-03-05 10:00:00']);

        $needsYou = collect($this->overview()['needs_you'])->keyBy('kind');

        $this->assertSame(['kind' => 'cards_due', 'count' => 1, 'cards' => [['account' => 'Travel card', 'amount' => 2960, 'due_on' => '2026-04-02']]], $needsYou['cards_due']);
        $this->assertSame(['kind' => 'accounts_off', 'count' => 1, 'accounts' => [['account' => 'Everyday', 'day' => '2026-03-20', 'bank' => 876.6, 'hisabi' => 900, 'difference' => -23.4]]], $needsYou['accounts_off']);
        // Names and amounts, never a card's or an account's numbers
        $this->assertStringNotContainsString('9048', json_encode($needsYou->all()));
        $this->assertStringNotContainsString('4821', json_encode($needsYou->all()));
    }

    public function test_it_costs_no_more_than_the_home_and_the_same_however_much_there_is(): void
    {
        $queries = function (callable $call): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $call();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $overview = fn () => $queries(fn () => HisabiServer::tool(Overview::class, [])->assertOk());

        $budget = Budget::factory()->create(['name' => 'Food', 'amount' => 150, 'reoccurrence' => Budget::MONTHLY, 'period' => 1, 'start_at' => '2026-01-01']);
        $budget->categories()->attach($this->groceries);
        $this->add(Brand::factory()->create(['name' => 'NEW MERCHANT 42', 'category_id' => null]), 25, '2026-03-20 10:00:00');
        $this->add(null, 333, '2026-03-10 10:00:00');
        Sms::factory()->create(['transaction_id' => null]);

        $few = $overview();
        $this->assertLessThanOrEqual($queries(fn () => app(HomeService::class)->getHome($this->owner)), $few);

        foreach (range(1, 10) as $i) {
            $this->add(Brand::factory()->create(['name' => "NEW MERCHANT {$i}00", 'category_id' => null]), 10, '2026-03-20 10:00:00');
            $this->add(null, 10, '2026-03-11 10:00:00');
            Sms::factory()->create(['transaction_id' => null]);
            $category = Category::factory()->create(['name' => "Spending {$i}", 'type' => Category::EXPENSES]);
            $this->add(Brand::factory()->create(['name' => "Shop {$i}", 'category_id' => $category->id]), 100, '2026-03-12 10:00:00');
            Budget::factory()->create(['name' => "Budget {$i}", 'amount' => 50, 'reoccurrence' => Budget::MONTHLY, 'period' => 1, 'start_at' => '2026-01-01'])
                ->categories()->attach($category);
        }

        $this->assertSame($few, $overview());
    }

    public function test_it_is_read_only_and_there_for_a_connection_that_may_only_see(): void
    {
        HisabiServer::tool(Overview::class, [])->assertOk();

        $this->connect('ChatGPT', ['mcp:write']);
        HisabiServer::tool(Overview::class, [])->assertNotRegistered();
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(): array
    {
        $response = HisabiServer::tool(Overview::class, []);
        $response->assertOk();

        return [
            'stage' => $this->value($response, 'stage'),
            'month' => $this->value($response, 'month'),
            'needs_you' => $this->value($response, 'needs_you'),
        ];
    }

    private function add(?Brand $brand, float $amount, string $at): Transaction
    {
        return Transaction::factory()->create(['brand_id' => $brand?->id, 'amount' => $amount, 'created_at' => $at, 'note' => null]);
    }
}
