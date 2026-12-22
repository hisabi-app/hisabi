<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\FindTransactions;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * find_transactions: how an AI app gets a transaction's id before changing one.
 */
class FindTransactionsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Brand $cornerShop;
    private Brand $greenBakery;
    private Brand $payroll;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);

        // Reading needs only "See only"
        $this->connect('Claude', ['mcp:read']);

        $groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $salary = Category::factory()->create(['name' => 'Salary', 'type' => Category::INCOME]);
        $this->cornerShop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $groceries->id]);
        $this->greenBakery = Brand::factory()->create(['name' => 'Green Bakery', 'category_id' => $groceries->id]);
        $this->payroll = Brand::factory()->create(['name' => 'Payroll', 'category_id' => $salary->id]);

        $this->add($this->cornerShop, 45, '2026-12-03 18:42:05', 'Birthday cake');
        $this->add($this->cornerShop, 120, '2026-12-10 09:00:00');
        $this->add($this->greenBakery, 12.5, '2026-12-11 08:00:00', 'Bread for the CAKE stall');
        $this->add($this->payroll, 5000, '2026-12-01 09:00:00');
        $this->add($this->greenBakery, 30, '2026-11-20 08:00:00');
        // Its brand was deleted
        $this->add(null, 999, '2026-12-05 10:00:00', 'Left without a brand');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_every_transaction_latest_first_with_what_it_is(): void
    {
        HisabiServer::tool(FindTransactions::class, [])
            ->assertOk()
            ->assertStructuredContentPaths([
                'count' => 6,
                'currency' => 'AED',
                'transactions.0' => ['id' => 3, 'date' => '2026-12-11', 'amount' => 12.5, 'brand' => 'Green Bakery', 'category' => 'Groceries', 'type' => 'expenses', 'account' => null, 'direction' => 'out', 'note' => 'Bread for the CAKE stall'],
                'transactions.2' => ['id' => 6, 'date' => '2026-12-05', 'amount' => 999, 'brand' => 'No brand', 'category' => null, 'type' => null, 'account' => null, 'direction' => 'out', 'note' => 'Left without a brand'],
                'transactions.4.type' => 'income',
            ])
            ->assertStructuredContentPath('transactions', fn (array $rows) => array_column($rows, 'id') === [3, 2, 6, 1, 4, 5]);
    }

    public function test_text_matches_the_brand_name_or_the_note_in_any_case(): void
    {
        HisabiServer::tool(FindTransactions::class, ['text' => 'cake'])
            ->assertOk()
            ->assertStructuredContentPath('transactions', fn (array $rows) => array_column($rows, 'id') === [3, 1]);

        HisabiServer::tool(FindTransactions::class, ['text' => 'BAKERY'])
            ->assertOk()
            ->assertStructuredContentPaths(['count' => 2])
            ->assertStructuredContentPath('transactions', fn (array $rows) => array_column($rows, 'id') === [3, 5]);
    }

    public function test_by_brand_category_and_kind_of_money(): void
    {
        HisabiServer::tool(FindTransactions::class, ['brand' => 'corner shop'])
            ->assertOk()
            ->assertStructuredContentPath('transactions', fn (array $rows) => array_column($rows, 'id') === [2, 1]);

        HisabiServer::tool(FindTransactions::class, ['category' => 'Groceries'])
            ->assertOk()
            ->assertStructuredContentPaths(['count' => 4]);

        HisabiServer::tool(FindTransactions::class, ['type' => 'income'])
            ->assertOk()
            ->assertStructuredContentPaths(['count' => 1, 'transactions.0.brand' => 'Payroll']);

        HisabiServer::tool(FindTransactions::class, ['brand' => 'No brand'])
            ->assertOk()
            ->assertStructuredContentPaths(['count' => 1, 'transactions.0.id' => 6]);
    }

    public function test_no_brand_leaves_transfer_legs_out(): void
    {
        // A leg has no brand by design: it's a move between two accounts, not a transaction missing its brand
        Transaction::query()->create(['amount' => 700, 'direction' => Transaction::OUT, 'kind' => Transaction::TRANSFER, 'created_at' => '2026-12-06 10:00:00']);

        HisabiServer::tool(FindTransactions::class, ['brand' => 'No brand'])
            ->assertOk()
            ->assertStructuredContentPaths(['count' => 1, 'transactions.0.id' => 6]);
    }

    public function test_by_amount_exactly_or_in_a_range(): void
    {
        HisabiServer::tool(FindTransactions::class, ['amount' => 12.5])
            ->assertOk()
            ->assertStructuredContentPaths(['count' => 1, 'transactions.0.id' => 3]);

        HisabiServer::tool(FindTransactions::class, ['min_amount' => 30, 'max_amount' => 120])
            ->assertOk()
            ->assertStructuredContentPath('transactions', fn (array $rows) => array_column($rows, 'id') === [2, 1, 5]);
    }

    public function test_by_days_never_past_today(): void
    {
        // Dated ahead, as the app's own form allows
        $this->add($this->cornerShop, 70, '2026-12-28 10:00:00');

        HisabiServer::tool(FindTransactions::class, ['from' => '2026-12-05', 'to' => '2026-12-10'])
            ->assertOk()
            ->assertStructuredContentPath('transactions', fn (array $rows) => array_column($rows, 'id') === [2, 6]);

        HisabiServer::tool(FindTransactions::class, ['from' => '2026-12-11', 'to' => '2026-12-31'])
            ->assertOk()
            ->assertStructuredContentPaths(['count' => 1, 'transactions.0.id' => 3]);

        HisabiServer::tool(FindTransactions::class, ['from' => '2026-12-10', 'to' => '2026-12-05'])
            ->assertHasErrors(['The first day is after the last one.']);
        HisabiServer::tool(FindTransactions::class, ['from' => '2026-12-28'])
            ->assertHasErrors(['2026-12-28 is in the future.']);
        HisabiServer::tool(FindTransactions::class, ['to' => '20/12/2026'])
            ->assertHasErrors(['Dates must be YYYY-MM-DD']);
    }

    public function test_largest_first_with_a_limit_and_how_many_matched(): void
    {
        HisabiServer::tool(FindTransactions::class, ['sort' => 'largest', 'limit' => 2])
            ->assertOk()
            ->assertStructuredContentPaths(['count' => 6])
            ->assertStructuredContentPath('transactions', fn (array $rows) => array_column($rows, 'amount') === [5000, 999]);

        HisabiServer::tool(FindTransactions::class, ['limit' => 101])->assertHasErrors(['limit']);
        HisabiServer::tool(FindTransactions::class, ['sort' => 'oldest'])->assertHasErrors(['Sort is latest or largest.']);
        HisabiServer::tool(FindTransactions::class, ['type' => 'gifts'])->assertHasErrors(['The type is one of expenses, income, savings, investment.']);
    }

    public function test_an_unknown_brand_or_category_comes_back_with_the_closest_names(): void
    {
        HisabiServer::tool(FindTransactions::class, ['brand' => 'Florist'])->assertHasErrors(['No brand matches "Florist".', 'The closest:']);
        HisabiServer::tool(FindTransactions::class, ['category' => 'Pets'])->assertHasErrors(['No category matches "Pets".']);
    }

    public function test_it_reads_as_many_queries_for_many_rows_as_for_a_few(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            HisabiServer::tool(FindTransactions::class, ['limit' => 100])->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $few = $queries();

        foreach (range(1, 40) as $day) {
            $this->add(Brand::factory()->create(['category_id' => $this->cornerShop->category_id]), $day, '2026-10-01 10:00:00');
        }

        $this->assertSame($few, $queries());
    }

    private function add(?Brand $brand, float $amount, string $date, ?string $note = null): void
    {
        Transaction::factory()->create(['brand_id' => $brand?->id, 'amount' => $amount, 'created_at' => $date, 'note' => $note]);
    }
}
