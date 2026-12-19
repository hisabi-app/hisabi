<?php

namespace Tests\Feature\Assistant;

use App\Domains\Assistant\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ask's lookups leave out a transaction whose brand was deleted, as every other total does.
 */
class LookupWithoutBrandTest extends TestCase
{
    use RefreshDatabase;

    private LookupService $lookup;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-17 18:00:00');

        $this->lookup = app(LookupService::class);
        $groceries = Category::factory()->create(['name' => 'Groceries']);
        $salary = Category::factory()->create(['name' => 'Pay', 'type' => Category::INCOME]);
        $shop = Brand::factory()->create(['name' => 'Sample Grocer', 'category_id' => $groceries->id]);
        $employer = Brand::factory()->create(['name' => 'Sample Employer', 'category_id' => $salary->id]);

        Transaction::factory()->create(['brand_id' => $shop->id, 'amount' => 60, 'created_at' => '2026-11-03 10:00:00']);
        Transaction::factory()->create(['brand_id' => $employer->id, 'amount' => 1000, 'created_at' => '2026-11-01 09:00:00']);
        Transaction::factory()->create(['brand_id' => null, 'amount' => 999, 'created_at' => '2026-11-04 10:00:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_totals_balances_breakdowns_and_lists_leave_it_out(): void
    {
        $from = Carbon::parse('2026-11-01');
        $to = now();

        $this->assertSame(60.0, $this->lookup->total($from, $to, 'expenses')['total']);
        $this->assertSame(940.0, (float) $this->lookup->balance('net_worth')['total']);
        $this->assertSame([60.0], $this->lookup->breakdown($from, $to, 'brand', 'expenses', null, 5)->pluck('total')->map(fn ($total) => (float) $total)->all());

        $list = $this->lookup->transactionList($from, $to, 'expenses', null, null, 'latest', 10);
        $this->assertSame(1, $list['count']);
        $this->assertSame(['Sample Grocer'], $list['rows']->pluck('brand')->all());
    }
}
