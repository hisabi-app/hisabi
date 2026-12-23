<?php

namespace Tests\Feature\Home;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Account\Services\AccountService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Category\Models\Category;
use App\Domains\Currency\Jobs\FetchExchangeRates;
use App\Domains\Home\Services\HomeService;
use App\Domains\Transaction\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class NavigationPropsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-14 18:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_new_user_is_at_the_new_stage(): void
    {
        $this->assertNav(fn (AssertableInertia $page) => $page
            ->where('nav.stage', 'new')
            ->where('nav.has_budgets', false)
            ->where('nav.counts.brands', 0)
            ->where('nav.counts.budgets', 0));
    }

    public function test_less_than_a_month_of_transactions_is_the_early_stage(): void
    {
        Transaction::factory()->create(['created_at' => '2026-11-01 10:00:00']);

        $this->assertNav(fn (AssertableInertia $page) => $page->where('nav.stage', 'early'));
    }

    public function test_more_than_a_month_of_transactions_is_the_full_stage(): void
    {
        Transaction::factory()->create(['created_at' => '2026-09-20 10:00:00']);

        $this->assertNav(fn (AssertableInertia $page) => $page->where('nav.stage', 'full'));
    }

    public function test_it_counts_brands_with_transactions_but_no_category(): void
    {
        Transaction::factory()->create(['brand_id' => Brand::factory()->create(['category_id' => null])->id]);
        Transaction::factory()->create(['brand_id' => Brand::factory()->create(['category_id' => null])->id]);
        // Without transactions it isn't waiting on anything
        Brand::factory()->create(['category_id' => null]);
        Transaction::factory()->create(['brand_id' => Brand::factory()->create(['category_id' => Category::factory()->create()->id])->id]);

        $this->assertNav(fn (AssertableInertia $page) => $page->where('nav.counts.brands', 2));
    }

    public function test_it_counts_budgets_that_are_over_or_ahead_of_pace(): void
    {
        $category = Category::factory()->create();
        $brand = Brand::factory()->create(['category_id' => $category->id]);
        Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 900, 'created_at' => '2026-11-10 10:00:00']);

        $over = Budget::factory()->create(['amount' => 500, 'start_at' => '2026-01-01', 'reoccurrence' => Budget::MONTHLY]);
        $ahead = Budget::factory()->create(['amount' => 1000, 'start_at' => '2026-01-01', 'reoccurrence' => Budget::MONTHLY]);
        $onTrack = Budget::factory()->create(['amount' => 5000, 'start_at' => '2026-01-01', 'reoccurrence' => Budget::MONTHLY]);
        foreach ([$over, $ahead, $onTrack] as $budget) {
            $budget->categories()->attach($category->id);
        }

        $this->assertNav(fn (AssertableInertia $page) => $page
            ->where('nav.has_budgets', true)
            ->where('nav.counts.budgets', 2));
    }

    public function test_it_lists_the_open_accounts_with_their_balances_in_the_pages_order(): void
    {
        $everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]);
        BalanceCheck::create(['account_id' => $everyday->id, 'at' => '2026-11-01 23:59:59', 'balance' => 2500, 'source' => BalanceCheck::TYPED]);
        $card = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD]);
        Transaction::factory()->create(['account_id' => $card->id, 'direction' => Transaction::OUT, 'amount' => 120, 'created_at' => '2026-11-10 10:00:00']);
        $loan = Account::factory()->create(['name' => 'Home loan', 'kind' => Account::LOAN]);
        $savings = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS]);
        Account::factory()->create(['name' => 'Old', 'kind' => Account::CURRENT, 'closed_on' => '2026-01-01']);

        $this->assertNav(fn (AssertableInertia $page) => $page
            ->where('nav.accounts', [
                ['id' => $everyday->id, 'name' => 'Everyday', 'kind' => 'current', 'group' => 'cash', 'shown' => 2500, 'is_debt' => false, 'attention' => false, 'currency' => 'AED', 'rate' => 1, 'balance_main' => 2500],
                ['id' => $savings->id, 'name' => 'Rainy day', 'kind' => 'savings', 'group' => 'cash', 'shown' => 0, 'is_debt' => false, 'attention' => false, 'currency' => 'AED', 'rate' => 1, 'balance_main' => 0],
                ['id' => $card->id, 'name' => 'Travel card', 'kind' => 'credit_card', 'group' => 'cards', 'shown' => 120, 'is_debt' => true, 'attention' => false, 'currency' => 'AED', 'rate' => 1, 'balance_main' => 120],
                ['id' => $loan->id, 'name' => 'Home loan', 'kind' => 'loan', 'group' => 'loans', 'shown' => 0, 'is_debt' => true, 'attention' => false, 'currency' => 'AED', 'rate' => 1, 'balance_main' => 0],
            ]));
    }

    public function test_with_no_accounts_the_list_is_empty(): void
    {
        $this->assertNav(fn (AssertableInertia $page) => $page->where('nav.accounts', [])->where('nav.net_worth', 0));
    }

    public function test_the_net_worth_is_the_accounts_pages_figure(): void
    {
        Http::preventStrayRequests();
        Bus::fake([FetchExchangeRates::class]);
        config(['hisabi.currency' => 'AED']);

        $this->accountWithBalance('Everyday', Account::CURRENT, 2500.4);
        // A debt counts against it
        $card = $this->accountWithBalance('Travel card', Account::CREDIT_CARD, 0);
        Transaction::factory()->create(['account_id' => $card->id, 'direction' => Transaction::OUT, 'amount' => 120.15, 'created_at' => '2026-11-10 10:00:00']);
        // Dollars at today's rate (the peg)
        $this->accountWithBalance('Index fund', Account::INVESTMENT, 1000, 'USD');
        // Left out of totals, with no rate at all, and closed: none of them count
        $this->accountWithBalance('Rainy day', Account::SAVINGS, 5000)->update(['exclude_from_totals' => true]);
        $this->accountWithBalance('Kuwait cash', Account::CASH, 100, 'KWD');
        $this->accountWithBalance('Old', Account::CURRENT, 900)->update(['closed_on' => '2026-10-01']);

        $user = User::factory()->create();
        $netWorth = $this->actingAs($user)->getJson('/api/v1/accounts')->assertOk()->json('net_worth');

        $this->assertSame(2500.4 - 120.15 + 3672.5, $netWorth);
        $this->get('/budgets')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('nav.net_worth', $netWorth));
    }

    public function test_the_accounts_take_a_fixed_number_of_queries_however_many_there_are(): void
    {
        $queries = function (): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(HomeService::class)->getNavigation();
            $all = count(DB::getQueryLog());

            DB::flushQueryLog();
            app(AccountService::class)->navigation();
            $accounts = count(DB::getQueryLog());

            DB::flushQueryLog();
            app(AccountService::class)->sidebar();
            $withNetWorth = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$all, $accounts, $withNetWorth];
        };

        $this->accountWithActivity(Account::CURRENT);
        [$withOne, $accountsWithOne, $withNetWorth] = $queries();
        // Three for the balances, three for what needs a look (gaps with the bank, cards due soon); the net worth
        // adds up the same balances, so none more
        $this->assertSame([6, 6], [$accountsWithOne, $withNetWorth]);

        foreach ([Account::SAVINGS, Account::CREDIT_CARD, Account::CREDIT_CARD, Account::LOAN, Account::INVESTMENT, Account::PROPERTY, Account::CASH] as $kind) {
            $this->accountWithActivity($kind);
        }

        $this->assertSame([$withOne, 6, 6], $queries());
    }

    public function test_guests_get_no_navigation(): void
    {
        $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->where('nav', null));
    }

    private function accountWithBalance(string $name, string $kind, float $balance, string $currency = 'AED'): Account
    {
        $account = Account::factory()->create(['name' => $name, 'kind' => $kind, 'currency' => $currency]);
        BalanceCheck::create(['account_id' => $account->id, 'at' => '2026-11-01 23:59:59', 'balance' => $balance, 'source' => BalanceCheck::TYPED]);

        return $account;
    }

    private function accountWithActivity(string $kind): void
    {
        $account = Account::factory()->create(['kind' => $kind]);
        BalanceCheck::create(['account_id' => $account->id, 'at' => '2026-11-01 23:59:59', 'balance' => 1000, 'source' => BalanceCheck::TYPED]);
        Transaction::factory()->create(['account_id' => $account->id, 'amount' => 25, 'created_at' => '2026-11-05 10:00:00']);
    }

    private function assertNav(callable $assert): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/budgets')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $assert($page));
    }
}
