<?php

namespace Tests\Feature\Transfers;

use App\Domains\Account\Models\Account;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Transfers in lists: one row for both legs across accounts, each leg on one account's list and its activity,
 * the home's recent, the export, the kiosk, and queries that don't grow with the rows. Invented data.
 */
class TransferListsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Account $everyday;
    private Account $savings;
    private Brand $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');

        $this->user = User::factory()->create();
        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]);
        $this->savings = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS]);
        $this->shop = Brand::factory()->create([
            'name' => 'Corner Shop',
            'category_id' => Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES])->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_list_shows_a_transfer_once_and_counts_it_once(): void
    {
        $purchase = $this->purchase(30, '2026-12-19 09:00:00');
        $transfer = $this->transfer(1000, '2026-12-18 09:00:00');
        $waiting = $this->leg($this->savings, Transaction::IN, 55, '2026-12-17 09:00:00');

        $this->actingAs($this->user)->getJson('/api/v1/transactions')
            ->assertOk()
            ->assertJsonPath('paginatorInfo.total', 3)
            ->assertJsonPath('data.0.id', $waiting->id)
            ->assertJsonPath('data.0.transfer.waiting', true)
            ->assertJsonPath('data.0.transfer.to.id', $this->savings->id)
            ->assertJsonPath('data.0.transfer.from', null)
            ->assertJsonPath('data.1.id', $transfer->out_transaction_id)
            ->assertJsonPath('data.1.brand.name', 'Transfer')
            ->assertJsonPath('data.1.transfer.from.name', 'Everyday')
            ->assertJsonPath('data.1.transfer.to.name', 'Rainy day')
            ->assertJsonPath('data.2.id', $purchase->id)
            ->assertJsonPath('data.2.transfer', null);
    }

    public function test_pages_stay_whole_with_transfers_left_out(): void
    {
        foreach (range(1, 5) as $day) {
            $this->transfer(100 + $day, "2026-12-0{$day} 09:00:00");
        }

        $this->actingAs($this->user)->getJson('/api/v1/transactions?perPage=2&page=3')
            ->assertJsonPath('paginatorInfo.total', 5)
            ->assertJsonPath('paginatorInfo.lastPage', 3)
            ->assertJsonCount(1, 'data');
    }

    public function test_an_account_shows_each_of_its_legs(): void
    {
        $transfer = $this->transfer(1000, '2026-12-18 09:00:00');

        $this->actingAs($this->user)->getJson("/api/v1/transactions?filter[account_id]={$this->savings->id}")
            ->assertJsonPath('paginatorInfo.total', 1)
            ->assertJsonPath('data.0.id', $transfer->in_transaction_id)
            ->assertJsonPath('data.0.direction', Transaction::IN)
            ->assertJsonPath('data.0.transfer.from.id', $this->everyday->id)
            ->assertJsonPath('data.0.transfer.to.id', $this->savings->id);

        $this->actingAs($this->user)->getJson("/api/v1/transactions?filter[account_id]={$this->everyday->id}")
            ->assertJsonPath('paginatorInfo.total', 1)
            ->assertJsonPath('data.0.id', $transfer->out_transaction_id);
    }

    public function test_the_account_activity_shows_its_legs_with_their_transfer(): void
    {
        $transfer = $this->transfer(1000, '2026-12-18 09:00:00');

        $this->actingAs($this->user)->getJson("/api/v1/accounts/{$this->savings->id}/activity")
            ->assertOk()
            ->assertJsonPath('items.0.transaction.id', $transfer->in_transaction_id)
            ->assertJsonPath('items.0.transaction.brand.name', 'Transfer')
            ->assertJsonPath('items.0.transaction.transfer.id', $transfer->id)
            ->assertJsonPath('items.0.transaction.transfer.from.name', 'Everyday')
            ->assertJsonPath('items.0.balance_after', 1000);

        $this->actingAs($this->user)->getJson("/api/v1/accounts/{$this->everyday->id}/activity")
            ->assertJsonPath('items.0.transaction.transfer.to.name', 'Rainy day')
            ->assertJsonPath('items.0.balance_after', -1000);
    }

    public function test_without_a_brand_leaves_legs_out(): void
    {
        $this->transfer(1000, '2026-12-18 09:00:00');
        $this->leg($this->savings, Transaction::IN, 55, '2026-12-17 09:00:00');
        $brandless = Transaction::query()->create(['amount' => 9, 'account_id' => $this->everyday->id, 'created_at' => '2026-12-16 09:00:00']);

        $this->actingAs($this->user)->getJson('/api/v1/transactions?filter[brand_id]=none')
            ->assertJsonPath('paginatorInfo.total', 1)
            ->assertJsonPath('data.0.id', $brandless->id);

        $this->actingAs($this->user)->getJson('/api/v1/home')->assertJsonPath('data.needs_you.no_brand', 1);
    }

    public function test_the_home_shows_a_transfer_once_in_recent(): void
    {
        $this->purchase(30, '2026-12-19 09:00:00');
        $transfer = $this->transfer(1000, '2026-12-18 09:00:00');

        $this->actingAs($this->user)->getJson('/api/v1/home')
            ->assertJsonCount(2, 'data.recent')
            ->assertJsonPath('data.recent.1.id', $transfer->out_transaction_id)
            ->assertJsonPath('data.recent.1.transfer.to.name', 'Rainy day');
    }

    public function test_the_kiosk_footer_skips_legs(): void
    {
        $purchase = $this->purchase(30, '2026-12-19 09:00:00');
        $this->transfer(1000, '2026-12-19 10:00:00');

        $this->actingAs($this->user)->getJson('/api/v1/kiosk')->assertJsonPath('data.latest.id', $purchase->id);
    }

    public function test_the_export_says_where_a_leg_went(): void
    {
        $this->transfer(1000, '2026-12-18 09:00:00');
        $untracked = $this->leg($this->everyday, Transaction::OUT, 40, '2026-12-19 09:00:00');
        Transfer::query()->create(['out_transaction_id' => $untracked->id]);
        $this->leg($this->savings, Transaction::IN, 55, '2026-12-19 10:00:00');
        $this->purchase(30, '2026-12-19 11:00:00');

        $content = $this->actingAs($this->user)->get('/api/v1/transactions/export')->streamedContent();
        $rows = array_map(fn (string $line) => str_getcsv($line, escape: ''), array_values(array_filter(explode("\n", ltrim($content, "\u{FEFF}")))));

        // The Transfer column, before the currency columns that came after it
        $this->assertSame('Transfer', $rows[0][8]);
        $this->assertSame(['to Rainy day', 'from Everyday', "to an account you don't track", 'from an account not chosen yet', ''], array_map(fn (array $row) => $row[8], array_slice($rows, 1)));
    }

    public function test_lists_and_the_home_take_the_same_queries_however_many_transfers(): void
    {
        $count = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->user)->getJson($url)->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        $urls = ['/api/v1/transactions', "/api/v1/transactions?filter[account_id]={$this->savings->id}", '/api/v1/home', "/api/v1/accounts/{$this->savings->id}/activity"];

        $add = function (int $day): void {
            $at = sprintf('2026-12-%02d', $day);
            $this->transfer(10 + $day, "{$at} 09:00:00");
            $this->leg($this->savings, Transaction::IN, 700 + $day, "{$at} 10:00:00");
            $this->leg($this->everyday, Transaction::OUT, 300 + $day, "{$at} 11:00:00");
            // Looks like a transfer, with the money in on the other account
            $this->purchase(50 + $day, "{$at} 11:00:00");
            Transaction::query()->create(['amount' => 50 + $day, 'account_id' => $this->savings->id, 'direction' => Transaction::IN, 'created_at' => "{$at} 12:00:00"]);
        };

        // Past Needs you's ten of each, so its counts are read either way
        foreach (range(1, 6) as $day) {
            $add($day);
        }
        $before = array_map($count, $urls);

        foreach (range(7, 14) as $day) {
            $add($day);
        }

        $this->assertSame($before, array_map($count, $urls));
    }

    private function transfer(float $amount, string $at): Transfer
    {
        return Transfer::query()->create([
            'out_transaction_id' => $this->leg($this->everyday, Transaction::OUT, $amount, $at)->id,
            'in_transaction_id' => $this->leg($this->savings, Transaction::IN, $amount, $at)->id,
        ]);
    }

    private function leg(Account $account, string $direction, float $amount, string $at): Transaction
    {
        return Transaction::query()->create([
            'amount' => $amount,
            'account_id' => $account->id,
            'direction' => $direction,
            'kind' => Transaction::TRANSFER,
            'created_at' => $at,
        ]);
    }

    private function purchase(float $amount, string $at): Transaction
    {
        return Transaction::query()->create([
            'amount' => $amount,
            'brand_id' => $this->shop->id,
            'account_id' => $this->everyday->id,
            'created_at' => $at,
        ]);
    }
}
