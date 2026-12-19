<?php

namespace Tests\Unit\Domains\Transaction\Services;

use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A transaction whose brand was deleted counts in no category, so every total leaves it out.
 */
class LedgerWithoutBrandTest extends TestCase
{
    use RefreshDatabase;

    private Ledger $ledger;
    private Category $groceries;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 12:00:00');

        $this->ledger = app(Ledger::class);
        $this->groceries = Category::factory()->create(['type' => Category::EXPENSES]);
        $salary = Category::factory()->create(['type' => Category::INCOME]);
        $savings = Category::factory()->create(['type' => Category::SAVINGS]);

        $shop = Brand::factory()->create(['category_id' => $this->groceries->id]);
        $employer = Brand::factory()->create(['category_id' => $salary->id]);
        $deposit = Brand::factory()->create(['category_id' => $savings->id]);

        Transaction::factory()->create(['brand_id' => $shop->id, 'amount' => 100, 'created_at' => '2026-11-05 10:00:00']);
        Transaction::factory()->create(['brand_id' => $employer->id, 'amount' => 1000, 'created_at' => '2026-11-01 09:00:00']);
        Transaction::factory()->create(['brand_id' => $deposit->id, 'amount' => 200, 'created_at' => '2026-11-02 09:00:00']);

        // Its brand was deleted
        Transaction::factory()->create(['brand_id' => null, 'amount' => 999, 'created_at' => '2026-11-05 11:00:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_type_totals_leave_it_out(): void
    {
        $this->assertSame(100.0, $this->ledger->spending());
        $this->assertSame(1000.0, $this->ledger->total(Category::INCOME));
        $this->assertSame(200.0, $this->ledger->total(Category::SAVINGS));
        $this->assertSame(100.0, $this->ledger->spending([Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30 23:59:59')]));
    }

    public function test_net_worth_and_cash_leave_it_out(): void
    {
        $this->assertSame(900.0, $this->ledger->netWorth());
        $this->assertSame(700.0, $this->ledger->cash());
    }

    public function test_per_category_and_per_day_totals_leave_it_out(): void
    {
        $this->assertSame([100.0], $this->ledger->byCategory(Category::EXPENSES)->pluck('total')->all());
        $this->assertSame(
            ['2026-11-05' => 100.0],
            $this->ledger->dailyByCategory([$this->groceries->id], Carbon::parse('2026-11-01'), Carbon::parse('2026-12-01'))[$this->groceries->id]->all()
        );
        $this->assertSame(['2026-11-05' => 100.0], $this->ledger->totalsByPeriod($this->ledger->ofType(Category::EXPENSES), Ledger::DAY)->all());
        $this->assertSame(100.0, $this->ledger->sum($this->ledger->inCategories([$this->groceries->id])));

        $running = $this->ledger->runningDaily(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-06'));
        $this->assertSame(100.0, (float) end($running));
    }
}
