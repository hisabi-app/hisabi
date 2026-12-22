<?php

namespace Tests\Feature\Accounts;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Net worth, cash, savings and investments: the category formulas with no accounts, the accounts' balances once there's one.
 */
class NetWorthWithAccountsTest extends TestCase
{
    use RefreshDatabase;

    private Brand $salary;
    private Brand $food;
    private Brand $fund;
    private Brand $broker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-20 12:00:00');
        $brand = fn (string $type) => Brand::factory()->create(['category_id' => Category::factory()->create(['type' => $type])->id]);
        $this->salary = $brand(Category::INCOME);
        $this->food = $brand(Category::EXPENSES);
        $this->fund = $brand(Category::SAVINGS);
        $this->broker = $brand(Category::INVESTMENT);
    }

    public function test_without_accounts_every_balance_is_the_category_formula_as_before(): void
    {
        $this->categoryHistory();
        $ledger = app(Ledger::class);
        $lookup = app(LookupService::class);

        $this->assertFalse($ledger->hasAccounts());
        $this->assertSame(7000.0, $ledger->netWorth());
        $this->assertSame(5500.0, $ledger->cash());
        $this->assertSame(1000.0, $lookup->balance('savings')['total']);
        $this->assertSame(500.0, $lookup->balance('investment')['total']);
        $this->assertSame(7000.0, $lookup->balance('net_worth')['total']);
        // Income − expenses in the range, as always
        $this->assertSame(7000.0, $ledger->netChange([Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30 23:59:59')]));
        $this->actingAs(User::factory()->create())->getJson('/api/v1/metrics/net-worth')->assertJsonPath('data.value', 7000);
    }

    public function test_an_account_left_out_of_net_worth_keeps_the_category_figures(): void
    {
        $this->categoryHistory();
        $excluded = Account::factory()->create(['exclude_from_totals' => true]);
        $this->check($excluded, 50000, '2026-12-01');
        $ledger = app(Ledger::class);
        $lookup = app(LookupService::class);

        // An account that doesn't count toward totals is as good as none: the formulas stay the category ones
        $this->assertFalse($ledger->hasAccounts());
        $this->assertSame(7000.0, $ledger->netWorth());
        $this->assertSame(5500.0, $ledger->cash());
        $savings = $lookup->balance('savings');
        $this->assertSame(1000.0, $savings['total']);
        $this->assertSame('categories', $savings['from']);

        $withExcludedAccount = $this->actingAs(User::factory()->create())->getJson('/api/v1/metrics/net-worth-trend')->assertOk()->json('data');
        $excluded->delete();
        $this->assertSame($withExcludedAccount, $this->getJson('/api/v1/metrics/net-worth-trend')->assertOk()->json('data'));
    }

    public function test_closed_accounts_alone_keep_the_category_figures(): void
    {
        $this->categoryHistory();
        $closed = Account::factory()->create(['closed_on' => '2026-06-01']);
        $this->check($closed, 50000, '2026-05-01');
        $ledger = app(Ledger::class);
        $lookup = app(LookupService::class);

        // A closed account doesn't count either, so the same fallback applies
        $this->assertFalse($ledger->hasAccounts());
        $this->assertSame(7000.0, $ledger->netWorth());
        $this->assertSame(5500.0, $ledger->cash());
        $savings = $lookup->balance('savings');
        $this->assertSame(1000.0, $savings['total']);
        $this->assertSame('categories', $savings['from']);

        $withClosedAccount = $this->actingAs(User::factory()->create())->getJson('/api/v1/metrics/net-worth-trend')->assertOk()->json('data');
        $closed->delete();
        $this->assertSame($withClosedAccount, $this->getJson('/api/v1/metrics/net-worth-trend')->assertOk()->json('data'));
    }

    public function test_with_accounts_net_worth_is_what_the_counted_accounts_hold_less_what_is_owed(): void
    {
        $this->categoryHistory();
        $this->accounts();
        $ledger = app(Ledger::class);

        // 1,000 current + 200 cash + 5,000 savings − 300 owed on the card; the left-out and closed ones don't count,
        // and transactions on no account count in no account
        $this->assertSame(5900.0, $ledger->netWorth());
        $this->assertSame(1200.0, $ledger->cash());
        $this->actingAs(User::factory()->create())->getJson('/api/v1/metrics/net-worth')->assertJsonPath('data.value', 5900);
        $this->getJson('/api/v1/accounts')->assertJsonPath('net_worth', 5900);
    }

    public function test_ask_and_the_ai_apps_read_the_same_balances_from_the_accounts(): void
    {
        $this->categoryHistory();
        $this->accounts();
        $lookup = app(LookupService::class);

        $this->assertSame(5900.0, $lookup->balance('net_worth')['total']);
        $this->assertSame(1200.0, $lookup->balance('cash')['total']);
        $this->assertSame(5000.0, $lookup->balance('savings')['total']);
        // The only investment account is left out of totals
        $this->assertSame(0.0, $lookup->balance('investment')['total']);

        $savings = $lookup->balance('savings');
        // 4,000 at the end of November, so 1,000 more since the month started
        $this->assertSame(4000.0, $savings['month_start']);
        $this->assertCount(12, $savings['points']);
        $this->assertSame(['label' => 'Dec', 'value' => 5000.0], end($savings['points']));
        $this->assertSame(['label' => 'Nov', 'value' => 4000.0], $savings['points'][10]);
    }

    public function test_a_closed_account_counts_in_the_months_before_it_closed(): void
    {
        $old = Account::factory()->create(['closed_on' => '2026-11-10']);
        $this->check($old, 700, '2026-10-15');
        $current = Account::factory()->create();
        $this->check($current, 1000, '2026-10-01');
        $ledger = app(Ledger::class);

        $this->assertSame(1700.0, $ledger->netWorth(Carbon::parse('2026-10-31 23:59:59')));
        $this->assertSame(1000.0, $ledger->netWorth(Carbon::parse('2026-11-30 23:59:59')));
        $this->assertSame(1000.0, $ledger->netWorth());
        $this->assertSame([1700.0, 1000.0, 1000.0], $ledger->accountTotals('net_worth', ['2026-10-31', '2026-11-30', null]));
        $this->assertSame(-700.0, $ledger->netChange([Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30 23:59:59')]));
    }

    public function test_the_net_worth_trend_follows_the_accounts_month_by_month(): void
    {
        $current = Account::factory()->create();
        $this->check($current, 1000, '2026-10-01');
        $this->flow($current, 'in', 500, '2026-11-05 10:00:00');
        $card = Account::factory()->create(['kind' => Account::CREDIT_CARD]);
        $this->flow($card, 'out', 200, '2026-12-03 10:00:00');

        $this->actingAs(User::factory()->create())
            ->getJson('/api/v1/metrics/net-worth-trend')
            ->assertOk()
            ->assertJsonPath('data', [
                ['label' => '2026-10', 'value' => 1000],
                ['label' => '2026-11', 'value' => 1500],
                ['label' => '2026-12', 'value' => 1300],
            ]);
    }

    // Income 10,000, spending 3,000, 1,000 saved and 500 invested, none of it on an account
    private function categoryHistory(): void
    {
        foreach ([[$this->salary, 10000], [$this->food, 3000], [$this->fund, 1000], [$this->broker, 500]] as [$brand, $amount]) {
            Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => $amount, 'created_at' => '2026-11-10 10:00:00']);
        }
    }

    private function accounts(): void
    {
        $this->check(Account::factory()->create(['kind' => Account::CURRENT]), 1000, '2026-12-01');
        $this->check(Account::factory()->create(['kind' => Account::CASH]), 200, '2026-12-01');
        $savings = Account::factory()->create(['kind' => Account::SAVINGS]);
        $this->check($savings, 4000, '2026-11-30');
        $this->flow($savings, 'in', 1000, '2026-12-05 10:00:00');
        $this->check(Account::factory()->create(['kind' => Account::CREDIT_CARD]), 300, '2026-12-01');
        $this->check(Account::factory()->create(['kind' => Account::INVESTMENT, 'exclude_from_totals' => true]), 9999, '2026-12-01');
        $this->check(Account::factory()->create(['kind' => Account::CURRENT, 'closed_on' => '2026-12-10']), 750, '2026-12-01');
    }

    private function flow(Account $account, string $direction, float $amount, string $at): void
    {
        Transaction::factory()->create(['account_id' => $account->id, 'direction' => $direction, 'amount' => $amount, 'created_at' => $at]);
    }

    private function check(Account $account, float $balance, string $day): void
    {
        BalanceCheck::create(['account_id' => $account->id, 'at' => "{$day} 23:59:59", 'balance' => $balance, 'source' => BalanceCheck::TYPED]);
    }
}
