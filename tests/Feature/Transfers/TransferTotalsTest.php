<?php

namespace Tests\Feature\Transfers;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Account\Services\AccountService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Legs have no brand, so no total by category ever sees them: spending, income, budgets, insights and the kiosk
 * read the same with transfers as without, but for the income split, where money moved into a savings account is
 * saved. Balances move on both accounts. Invented data.
 */
class TransferTotalsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Account $everyday;
    private Account $savings;
    private Account $card;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');

        $this->user = User::factory()->create();
        $this->everyday = Account::factory()->create(['name' => 'Everyday']);
        $this->savings = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS]);
        $this->card = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD]);

        foreach ([$this->everyday, $this->savings, $this->card] as $account) {
            BalanceCheck::query()->create(['account_id' => $account->id, 'at' => '2026-11-30 23:59:59', 'balance' => $account->is($this->everyday) ? 5000 : 0, 'source' => BalanceCheck::TYPED]);
        }

        $groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $pay = Category::factory()->create(['name' => 'Pay', 'type' => Category::INCOME]);
        $saving = Category::factory()->create(['name' => 'Saving', 'type' => Category::SAVINGS]);
        $shop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $groceries->id]);
        $employer = Brand::factory()->create(['name' => 'Acme', 'category_id' => $pay->id]);
        $fund = Brand::factory()->create(['name' => 'Car Fund', 'category_id' => $saving->id]);

        foreach ([[$employer, 9000, $this->everyday, Transaction::IN, '2026-12-01'], [$shop, 120, $this->card, Transaction::OUT, '2026-12-05'], [$shop, 80, $this->everyday, Transaction::OUT, '2026-12-12'], [$fund, 500, $this->everyday, Transaction::OUT, '2026-12-03'], [$shop, 60, $this->card, Transaction::OUT, '2026-11-20']] as [$brand, $amount, $account, $direction, $day]) {
            Transaction::query()->create(['brand_id' => $brand->id, 'amount' => $amount, 'account_id' => $account->id, 'direction' => $direction, 'created_at' => "{$day} 09:00:00"]);
        }

        Budget::factory()->create(['name' => 'Food', 'amount' => 1000, 'start_at' => '2026-01-01', 'reoccurrence' => Budget::MONTHLY])->categories()->attach($groceries->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_transfers_change_no_total_by_category(): void
    {
        $before = $this->totals();

        $this->move($this->everyday, $this->card, 180, '2026-12-15');
        $this->move($this->everyday, $this->savings, 1000, '2026-12-02');
        $this->move($this->savings, $this->everyday, 250, '2026-11-25');
        // Waiting and one-sided legs too
        Transaction::query()->create(['amount' => 333, 'account_id' => $this->everyday->id, 'direction' => Transaction::OUT, 'kind' => Transaction::TRANSFER, 'created_at' => '2026-12-10 10:00:00']);
        Transaction::query()->create(['amount' => 444, 'account_id' => $this->savings->id, 'direction' => Transaction::IN, 'kind' => Transaction::TRANSFER, 'created_at' => '2026-12-11 10:00:00']);

        // Money moved into a savings account is saved, in the income split only: 1,000 − 250 + 444
        $after = $this->totals();
        $this->assertEquals($before['metrics']['income-allocation']['data']['saved'] + 1194, $after['metrics']['income-allocation']['data']['saved']);
        $after['metrics']['income-allocation']['data']['saved'] = $before['metrics']['income-allocation']['data']['saved'];

        $this->assertSame($before, $after);
    }

    public function test_balances_move_on_both_accounts(): void
    {
        $accounts = app(AccountService::class);
        // The November purchase sits before the cards' check, which says nothing was owed then
        $this->assertSame([13420.0, 0.0, 120.0], [$accounts->find($this->everyday->id)->shown(), $accounts->find($this->savings->id)->shown(), $accounts->find($this->card->id)->shown()]);
        $netWorth = app(Ledger::class)->netWorth();

        $this->move($this->everyday, $this->card, 120, '2026-12-15');
        $this->move($this->everyday, $this->savings, 1000, '2026-12-16');

        // Money left the current account, what's owed on the card went down, the savings went up
        $this->assertSame([12300.0, 1000.0, 0.0], [$accounts->find($this->everyday->id)->shown(), $accounts->find($this->savings->id)->shown(), $accounts->find($this->card->id)->shown()]);
        // Moving money between your own accounts leaves you as rich as you were
        $this->assertSame($netWorth, app(Ledger::class)->netWorth());
    }

    private function move(Account $from, Account $to, float $amount, string $day): void
    {
        $this->actingAs($this->user)->postJson('/api/v1/transfers', [
            'from_account_id' => $from->id,
            'to_account_id' => $to->id,
            'amount' => $amount,
            'created_at' => $day,
        ])->assertCreated();
    }

    /**
     * Every total by category the app shows: the Ledger's, the home's month and budgets, insights, the kiosk.
     */
    private function totals(): array
    {
        $ledger = app(Ledger::class);
        $range = ['from' => '2026-11-01', 'to' => '2026-12-31'];
        $metrics = [];

        foreach (['category-breakdown', 'top-brands', 'spending-over-time', 'income-allocation', 'circle-pack'] as $metric) {
            $metrics[$metric] = $this->actingAs($this->user)->getJson('/api/v1/metrics/' . $metric . '?' . http_build_query($range))->assertOk()->json();
        }

        $home = $this->actingAs($this->user)->getJson('/api/v1/home')->assertOk()->json('data');
        $kiosk = $this->actingAs($this->user)->getJson('/api/v1/kiosk')->assertOk()->json('data');

        return [
            'spending' => $ledger->spending(),
            'income' => $ledger->total(Category::INCOME),
            'savings' => $ledger->total(Category::SAVINGS),
            'month' => $home['month'],
            'budgets' => array_map(fn (array $budget) => $budget['total_transactions_amount'] ?? $budget, $home['budgets']),
            'metrics' => $metrics,
            'kiosk' => [$kiosk['spent'] ?? null, $kiosk['categories'] ?? null, $kiosk['budgets'] ?? null],
        ];
    }
}
