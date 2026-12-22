<?php

namespace Tests\Feature\Api\V1;

use App\Domains\Account\Models\Account;
use App\Domains\Brand\Models\Brand;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Category\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TransactionExportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    private function rows(string $csv): array
    {
        $this->assertStringStartsWith("\u{FEFF}", $csv);

        $lines = preg_split('/\R/', trim(substr($csv, strlen("\u{FEFF}"))));

        return array_map(fn ($line) => str_getcsv($line, escape: ''), $lines);
    }

    public function test_it_requires_authentication(): void
    {
        $this->getJson('/api/v1/transactions/export')->assertStatus(401);
    }

    public function test_it_downloads_every_transaction_oldest_first(): void
    {
        $this->travelTo('2026-12-19 10:00:00');

        $groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $salary = Category::factory()->create(['name' => 'Salary', 'type' => Category::INCOME]);
        $carrefour = Brand::factory()->create(['name' => 'Carrefour', 'category_id' => $groceries->id]);
        $employer = Brand::factory()->create(['name' => 'Acme', 'category_id' => $salary->id]);

        Transaction::factory()->create(['brand_id' => $carrefour->id, 'amount' => 45.5, 'note' => 'Weekly shop, milk', 'created_at' => '2026-12-03 18:20:00']);
        Transaction::factory()->create(['brand_id' => $employer->id, 'amount' => 20000, 'note' => null, 'created_at' => '2026-11-28 09:00:00']);

        $response = $this->actingAs($this->user)->get('/api/v1/transactions/export');

        $response->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertDownload('hisabi-transactions-2026-12-19.csv');

        $this->assertSame([
            ['Date', 'Amount (AED)', 'Brand', 'Category', 'Type', 'Note', 'Account', 'Direction', 'Transfer', 'Currency', 'Amount in currency'],
            ['2026-11-28', '20000.00', 'Acme', 'Salary', 'Income', '', '', 'out', '', 'AED', '20000.00'],
            ['2026-12-03', '45.50', 'Carrefour', 'Groceries', 'Spending', 'Weekly shop, milk', '', 'out', '', 'AED', '45.50'],
        ], $this->rows($response->streamedContent()));
    }

    public function test_a_brand_without_a_category_leaves_category_and_type_empty(): void
    {
        $brand = Brand::factory()->create(['name' => 'NEW MERCHANT', 'category_id' => null]);
        Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 12, 'note' => null, 'created_at' => '2026-12-01']);

        $rows = $this->rows($this->actingAs($this->user)->get('/api/v1/transactions/export')->streamedContent());

        $this->assertSame(['2026-12-01', '12.00', 'NEW MERCHANT', '', '', '', '', 'out', '', 'AED', '12.00'], $rows[1]);
    }

    public function test_a_transaction_without_a_brand_leaves_brand_category_and_type_empty(): void
    {
        Transaction::factory()->create(['brand_id' => null, 'amount' => 9, 'note' => null, 'created_at' => '2026-12-02']);

        $rows = $this->rows($this->actingAs($this->user)->get('/api/v1/transactions/export')->streamedContent());

        $this->assertSame(['2026-12-02', '9.00', '', '', '', '', '', 'out', '', 'AED', '9.00'], $rows[1]);
    }

    public function test_amounts_keep_a_third_decimal_when_there_is_one(): void
    {
        $brand = Brand::factory()->create(['name' => 'Example Mart']);
        Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 12.5, 'note' => null, 'created_at' => '2026-12-01']);
        Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 12.345, 'note' => null, 'created_at' => '2026-12-02']);
        Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 1200, 'note' => null, 'created_at' => '2026-12-03']);

        $rows = $this->rows($this->actingAs($this->user)->get('/api/v1/transactions/export')->streamedContent());

        $this->assertSame(['12.50', '12.345', '1200.00'], array_column(array_slice($rows, 1), 1));
    }

    public function test_text_that_looks_like_a_formula_stays_text(): void
    {
        $brand = Brand::factory()->create(['name' => '=HYPERLINK("x")']);
        Transaction::factory()->create(['brand_id' => $brand->id, 'note' => '+1 for dinner', 'created_at' => '2026-12-01']);

        $rows = $this->rows($this->actingAs($this->user)->get('/api/v1/transactions/export')->streamedContent());

        $this->assertSame("'=HYPERLINK(\"x\")", $rows[1][2]);
        $this->assertSame("'+1 for dinner", $rows[1][5]);
    }

    public function test_each_row_says_its_account_and_direction(): void
    {
        $pay = Category::factory()->create(['name' => 'Pay', 'type' => Category::INCOME]);
        $employer = Brand::factory()->create(['name' => 'Acme', 'category_id' => $pay->id]);
        $shop = Brand::factory()->create(['name' => 'Example Mart']);
        $everyday = Account::factory()->create(['name' => 'Everyday']);
        $odd = Account::factory()->create(['name' => '@Odd account']);

        Transaction::factory()->create(['brand_id' => $employer->id, 'amount' => 900, 'note' => null, 'created_at' => '2026-12-01', 'account_id' => $everyday->id, 'direction' => Transaction::IN]);
        Transaction::factory()->create(['brand_id' => $shop->id, 'amount' => 12, 'note' => null, 'created_at' => '2026-12-02', 'account_id' => $odd->id]);
        Transaction::factory()->create(['brand_id' => $shop->id, 'amount' => 7, 'note' => null, 'created_at' => '2026-12-03']);

        $rows = $this->rows($this->actingAs($this->user)->get('/api/v1/transactions/export')->streamedContent());

        $this->assertSame([
            ['Everyday', 'in', '', 'AED', '900.00'],
            // An account name that looks like a formula stays text too
            ["'@Odd account", 'out', '', 'AED', '12.00'],
            ['', 'out', '', 'AED', '7.00'],
        ], array_map(fn (array $row) => array_slice($row, 6), array_slice($rows, 1)));
    }

    public function test_the_accounts_are_read_a_chunk_at_a_time(): void
    {
        $shop = Brand::factory()->create(['name' => 'Example Mart']);
        $accounts = Account::factory()->count(3)->create();

        foreach (range(1, 12) as $day) {
            Transaction::factory()->create(['brand_id' => $shop->id, 'amount' => $day, 'created_at' => "2026-12-{$day}", 'account_id' => $accounts[$day % 3]->id]);
        }

        DB::enableQueryLog();
        $this->actingAs($this->user)->get('/api/v1/transactions/export')->streamedContent();
        $accountQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'from "accounts"'));

        // One for the chunk, never one per transaction
        $this->assertCount(1, $accountQueries);
    }

    public function test_with_no_transactions_it_downloads_just_the_header(): void
    {
        $rows = $this->rows($this->actingAs($this->user)->get('/api/v1/transactions/export')->streamedContent());

        $this->assertSame([['Date', 'Amount (AED)', 'Brand', 'Category', 'Type', 'Note', 'Account', 'Direction', 'Transfer', 'Currency', 'Amount in currency']], $rows);
    }
}
