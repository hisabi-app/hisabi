<?php

namespace Tests\Feature\Assistant;

use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The figures behind "Ask Claude", pinned so they stay the same wherever they're added up.
 */
class LookupFiguresTest extends TestCase
{
    use RefreshDatabase;

    private LookupService $lookup;
    private Category $groceries;
    private Brand $market;
    private Brand $corner;
    private Brand $unsorted;
    private Brand $salary;
    private Brand $saving;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-17 18:00:00');

        $this->lookup = app(LookupService::class);
        $this->groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES, 'color' => 'green', 'icon' => 'ShoppingCart']);
        $cafes = Category::factory()->create(['name' => 'Cafes', 'type' => Category::EXPENSES, 'color' => 'brown', 'icon' => 'Coffee']);
        $this->market = Brand::factory()->create(['name' => 'Example Market', 'category_id' => $this->groceries->id]);
        $this->corner = Brand::factory()->create(['name' => 'Corner Cafe', 'category_id' => $cafes->id]);
        $this->unsorted = Brand::factory()->create(['name' => 'Somewhere New', 'category_id' => null]);
        $this->salary = Brand::factory()->create(['name' => 'Payroll', 'category_id' => Category::factory()->create(['name' => 'Pay', 'type' => Category::INCOME])->id]);
        $this->saving = Brand::factory()->create(['name' => 'Rainy Day', 'category_id' => Category::factory()->create(['name' => 'Put Aside', 'type' => Category::SAVINGS])->id]);

        // Before the balance line's twelve months start (2025-12-01)
        $this->add($this->salary, 5000, '2025-06-01 09:00:00');
        $this->add($this->market, 400.25, '2025-06-03 10:00:00');
        $this->add($this->saving, 1000, '2025-07-01 10:00:00');
        // Inside them
        $this->add($this->salary, 6000, '2026-10-01 09:00:00');
        $this->add($this->market, 120.5, '2026-10-12 10:00:00');
        $this->add($this->corner, 30, '2026-10-21 08:00:00');
        $this->add($this->saving, 250, '2026-10-25 10:00:00');
        $this->add($this->market, 90.1, '2026-11-03 10:00:00');
        $this->add($this->corner, 12.4, '2026-11-03 08:00:00');
        $this->add($this->corner, 15, '2026-11-16 23:59:59');
        // No category: in no kind of money's total
        $this->add($this->unsorted, 77, '2026-11-04 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_brand_total_counts_a_brand_without_a_category(): void
    {
        $result = $this->lookup->total(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-17')->endOfDay(), 'expenses', null, $this->unsorted);

        $this->assertEquals(77, $result['total']);
        $this->assertEquals(array_fill(0, 3, 0) + [3 => 77], array_slice($result['daily'], 0, 4));
    }

    public function test_spending_leaves_out_brands_without_a_category(): void
    {
        $result = $this->lookup->total(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-17')->endOfDay(), 'expenses');

        $this->assertEquals(117.5, $result['total']);
        // The same point last month: 1 October to the 17th at 18:00
        $this->assertEquals(120.5, $result['previous']);
        $this->assertEquals(117.5, end($result['daily']));
        $this->assertEquals(150.5, end($result['previous_daily']));
    }

    public function test_a_trend_by_day_puts_each_day_in_its_own_point(): void
    {
        $points = $this->lookup->trend(Carbon::parse('2026-11-02'), Carbon::parse('2026-11-04')->endOfDay(), 'day', 'expenses');

        $this->assertEquals([0, 102.5, 0], array_column($points, 'value'));
    }

    public function test_a_trend_for_a_brand_without_a_category(): void
    {
        $points = $this->lookup->trend(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-17')->endOfDay(), 'month', 'expenses', null, $this->unsorted);

        $this->assertEquals([77], array_column($points, 'value'));
    }

    public function test_the_net_worth_line_adds_income_and_takes_away_spending_from_before_the_year(): void
    {
        $balance = $this->lookup->balance('net_worth');

        // 5000 + 6000 income, 400.25 + 120.5 + 30 + 90.1 + 12.4 + 15 spending
        $this->assertEquals(10331.75, $balance['total']);
        $this->assertEquals(round(app(Ledger::class)->netWorth(), 2), $balance['total']);
        $this->assertEquals(10449.25, $balance['month_start']);
        $this->assertEquals(array_fill(0, 10, 4599.75), array_slice(array_column($balance['points'], 'value'), 0, 10));
        $this->assertEquals([10449.25, 10331.75], array_slice(array_column($balance['points'], 'value'), -2));
    }

    public function test_cash_also_takes_away_savings(): void
    {
        $balance = $this->lookup->balance('cash');

        $this->assertEquals(9081.75, $balance['total']);
        $this->assertEquals(round(app(Ledger::class)->cash(), 2), $balance['total']);
        $this->assertEquals(3599.75, $balance['points'][0]['value']);
    }

    public function test_a_category_balance_adds_up_everything_in_it(): void
    {
        $balance = $this->lookup->balance('net_worth', $this->groceries);

        $this->assertEquals(610.85, $balance['total']);
        $this->assertEquals(520.75, $balance['month_start']);
    }

    public function test_a_brand_balance_adds_up_everything_it_ever_had(): void
    {
        $balance = $this->lookup->balance('net_worth', null, $this->corner);

        $this->assertEquals(57.4, $balance['total']);
        $this->assertEquals(30, $balance['month_start']);
    }

    public function test_a_brand_without_a_category_has_no_balance(): void
    {
        $balance = $this->lookup->balance('net_worth', null, $this->unsorted);

        $this->assertEquals(0, $balance['total']);
        $this->assertEquals(0, $balance['month_start']);
    }

    public function test_a_brand_breakdown_ranks_every_spending_brand_and_leaves_out_the_rest(): void
    {
        $rows = $this->lookup->breakdown(Carbon::parse('2026-10-01'), Carbon::parse('2026-11-17')->endOfDay(), 'brand', 'expenses', null, 10);

        $this->assertEquals([
            ['name' => 'Example Market', 'total' => 210.6, 'count' => 2, 'color' => 'green', 'icon' => 'ShoppingCart'],
            ['name' => 'Corner Cafe', 'total' => 57.4, 'count' => 3, 'color' => 'brown', 'icon' => 'Coffee'],
        ], $rows->all());
        $this->assertCount(1, $this->lookup->breakdown(Carbon::parse('2026-10-01'), Carbon::parse('2026-11-17')->endOfDay(), 'brand', 'expenses', null, 1));
    }

    public function test_a_category_breakdown_of_one_category_is_that_category(): void
    {
        $rows = $this->lookup->breakdown(Carbon::parse('2026-10-01'), Carbon::parse('2026-11-17')->endOfDay(), 'category', 'income', $this->groceries, 10);

        $this->assertEquals([['name' => 'Groceries', 'total' => 210.6, 'count' => 2, 'color' => 'green', 'icon' => 'ShoppingCart']], $rows->all());
    }

    public function test_a_category_breakdown_ranks_one_kind_of_money(): void
    {
        $rows = $this->lookup->breakdown(Carbon::parse('2026-10-01'), Carbon::parse('2026-11-17')->endOfDay(), 'category', 'expenses', null, 10);

        $this->assertEquals([
            ['name' => 'Groceries', 'total' => 210.6, 'count' => 2, 'color' => 'green', 'icon' => 'ShoppingCart'],
            ['name' => 'Cafes', 'total' => 57.4, 'count' => 3, 'color' => 'brown', 'icon' => 'Coffee'],
        ], $rows->all());
    }

    public function test_the_list_total_covers_every_match_not_just_the_rows_shown(): void
    {
        $result = $this->lookup->transactionList(Carbon::parse('2026-10-01'), Carbon::parse('2026-11-17')->endOfDay(), 'expenses', null, $this->corner, 'latest', 1);

        $this->assertSame(3, $result['count']);
        $this->assertEquals(57.4, $result['total']);
        $this->assertCount(1, $result['rows']);
    }

    private function add(Brand $brand, float $amount, string $at): void
    {
        Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => $amount, 'created_at' => $at]);
    }
}
