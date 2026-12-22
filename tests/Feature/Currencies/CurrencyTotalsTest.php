<?php

namespace Tests\Feature\Currencies;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Account\Services\AccountService;
use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Budget\Services\BudgetService;
use App\Domains\Category\Models\Category;
use App\Domains\Currency\Jobs\FetchExchangeRates;
use App\Domains\Currency\Models\ExchangeRate;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Domains\Transaction\Services\TransactionService;
use App\Domains\Transfer\Models\Transfer;
use App\Domains\Transfer\Services\TransferMatcher;
use App\Domains\Transfer\Services\TransferService;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Totals with accounts in other currencies: spending, budgets, the home, the kiosk and Insights in the main currency;
 * net worth and the group totals with each account at today's rate, month ends at theirs; an account with no rate
 * at all left out and asked about; transfers paired within one currency only; the queries bounded. Invented data.
 */
class CurrencyTotalsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Account $everyday;
    private Account $dollars;
    private Account $euros;
    private Category $groceries;
    private Brand $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);
        Http::preventStrayRequests();
        Bus::fake([FetchExchangeRates::class]);

        $this->user = User::factory()->create();
        $this->everyday = $this->account('Everyday', Account::CURRENT, 'AED', 10000);
        $this->dollars = $this->account('Index fund', Account::INVESTMENT, 'USD', 1000);
        $this->euros = $this->account('Euro savings', Account::SAVINGS, 'EUR', 500);
        foreach (['2026-10-31' => 4.0, '2026-11-30' => 4.1, '2026-12-20' => 4.2] as $day => $rate) {
            ExchangeRate::create(['day' => $day, 'currency' => 'EUR', 'rate' => $rate, 'source' => ExchangeRate::FETCHED]);
        }

        $this->groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $this->shop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $this->groceries->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_spending_on_accounts_in_other_currencies_counts_in_the_main_one_everywhere(): void
    {
        $budget = Budget::factory()->create(['name' => 'Food', 'amount' => 1000, 'reoccurrence' => Budget::MONTHLY, 'start_at' => '2026-01-01']);
        $budget->categories()->attach($this->groceries->id);
        $this->spend($this->everyday, 100, '2026-12-05 10:00:00');
        // 50 dollars at the peg, 20 euros at the rate on or before the 7th (30 Nov's)
        $this->spend($this->dollars, 50, '2026-12-06 10:00:00');
        $this->spend($this->euros, 20, '2026-12-07 10:00:00');
        $spent = 100 + 183.625 + 82;

        $ledger = app(Ledger::class);
        $this->assertSame($spent, $ledger->spending([Carbon::parse('2026-12-01'), now()]));
        $this->assertSame($spent, $ledger->byCategory(Category::EXPENSES, [Carbon::parse('2026-12-01'), now()])->first()['total']);
        $this->assertSame($spent, (float) $ledger->byBrand($ledger->ofType(Category::EXPENSES))->first()->total);
        $this->assertEqualsWithDelta($spent, app(BudgetService::class)->getCurrent()->first()->total_transactions_amount, 0.01);
        // Ask rounds to the fils it says
        $this->assertSame(round($spent, 2), app(LookupService::class)->total(Carbon::parse('2026-12-01'), now(), 'expenses')['total']);

        $this->actingAs($this->user)->getJson('/api/v1/home')->assertOk()->assertJsonPath('data.month.spent', $spent);
        $this->getJson('/api/v1/kiosk')->assertOk()->assertJsonPath('data.spent', $spent)->assertJsonPath('data.categories.0.total', $spent);
        $this->getJson('/api/v1/metrics/category-breakdown?from=2026-12-01&to=2026-12-20')->assertOk()->assertJsonFragment(['total' => $spent]);
    }

    public function test_net_worth_converts_each_account_at_todays_rate_and_each_month_end_at_its_own(): void
    {
        $today = 10000 + 3672.5 + 500 * 4.2;

        $response = $this->actingAs($this->user)->getJson('/api/v1/accounts')
            ->assertOk()
            ->assertJsonPath('net_worth', $today)
            ->assertJsonPath('groups.0.key', 'cash')
            ->assertJsonPath('groups.0.total', 10000 + 2100)
            ->assertJsonPath('groups.1.total', 3672.5)
            ->assertJsonPath('groups.1.accounts.0.currency', 'USD')
            ->assertJsonPath('groups.1.accounts.0.shown', 1000)
            ->assertJsonPath('groups.1.accounts.0.rate', 3.6725)
            ->assertJsonPath('groups.1.accounts.0.balance_main', 3672.5);
        $euros = collect($response->json('groups.0.accounts'))->firstWhere('name', 'Euro savings');
        $this->assertSame(['EUR', 500, 4.2, 2100], [$euros['currency'], $euros['shown'], $euros['rate'], $euros['balance_main']]);
        $everyday = collect($response->json('groups.0.accounts'))->firstWhere('name', 'Everyday');
        $this->assertSame(['AED', 10000, 1, 10000], [$everyday['currency'], $everyday['shown'], $everyday['rate'], $everyday['balance_main']]);

        $this->assertSame($today, app(Ledger::class)->netWorth());
        $this->assertSame($today, app(LookupService::class)->balance('net_worth')['total']);
        $this->getJson('/api/v1/metrics/net-worth')->assertOk()->assertJsonPath('data.value', $today);

        $nav = collect(app(AccountService::class)->navigation())->keyBy('name');
        $this->assertSame(['USD', 3.6725, 3672.5, 1000.0], [$nav['Index fund']['currency'], $nav['Index fund']['rate'], $nav['Index fund']['balance_main'], $nav['Index fund']['shown']]);
        $this->assertSame([4.2, 2100.0], [$nav['Euro savings']['rate'], $nav['Euro savings']['balance_main']]);

        // Month ends at that day's rate
        $points = collect($this->getJson('/api/v1/accounts/net-worth?period=1y')->assertOk()->json('points'))->pluck('value', 'date');
        $this->assertSame(10000 + 3672.5 + 500 * 4.0, $points['2026-10-31']);
        $this->assertSame(10000 + 3672.5 + 500 * 4.1, $points['2026-11-30']);
        $this->assertSame($today, $points['2026-12-20']);
        $this->assertSame(10000 + 3672.5 + 500 * 4.1, app(Ledger::class)->netWorth(Carbon::parse('2026-11-30 23:59:59')));
    }

    public function test_an_account_whose_currency_has_no_rate_is_left_out_never_counted_one_for_one_and_asked_about(): void
    {
        $dinars = $this->account('Kuwait cash', Account::CASH, 'KWD', 100);
        $this->spend($dinars, 10, '2026-12-10 10:00:00');
        $this->spend($this->everyday, 40, '2026-12-10 11:00:00');

        $response = $this->actingAs($this->user)->getJson('/api/v1/accounts')
            ->assertOk()
            ->assertJsonPath('net_worth', 9960 + 3672.5 + 2100)
            ->assertJsonPath('groups.0.total', 9960 + 2100);
        $dinarRow = collect($response->json('groups.0.accounts'))->firstWhere('name', 'Kuwait cash');
        $this->assertSame([90, null, null], [$dinarRow['shown'], $dinarRow['rate'], $dinarRow['balance_main']]);
        $this->assertSame(40.0, app(Ledger::class)->spending());
        $this->assertNull(collect(app(AccountService::class)->navigation())->firstWhere('name', 'Kuwait cash')['balance_main']);

        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('data.needs_you.no_rate', ['count' => 1, 'items' => [['currency' => 'KWD']]]);

        $this->putJson('/api/v1/exchange-rates/KWD', ['rate' => 12])->assertOk();

        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('data.needs_you.no_rate', ['count' => 0, 'items' => []]);
        $this->getJson('/api/v1/accounts')->assertJsonPath('net_worth', 9960 + 3672.5 + 2100 + 1080);
        $this->assertSame(160.0, app(Ledger::class)->spending());
    }

    public function test_with_only_the_main_currency_and_pegged_ones_nothing_is_asked_about(): void
    {
        $this->euros->delete();

        $this->actingAs($this->user)->getJson('/api/v1/home')->assertOk()->assertJsonPath('data.needs_you.no_rate', ['count' => 0, 'items' => []]);
        Bus::assertNotDispatchedAfterResponse(FetchExchangeRates::class);
    }

    public function test_a_transfer_between_two_currencies_says_what_arrived_and_is_never_spending(): void
    {
        $this->actingAs($this->user)->postJson('/api/v1/transfers', [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => $this->dollars->id,
            'amount' => 3672.5,
            'created_at' => '2026-12-18',
        ])->assertUnprocessable()->assertJsonValidationErrors(['received_amount' => 'Everyday is in AED and Index fund in USD: say how much arrived, in USD.']);

        $this->postJson('/api/v1/transfers', [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => $this->dollars->id,
            'amount' => 3672.5,
            'received_amount' => 1000,
            'created_at' => '2026-12-18',
        ])->assertCreated();

        $this->assertSame(0.0, app(Ledger::class)->spending());
        $this->getJson('/api/v1/accounts')
            ->assertJsonPath('groups.1.accounts.0.shown', 2000)
            ->assertJsonPath('net_worth', 10000 - 3672.5 + 7345 + 2100);
    }

    public function test_transfers_are_suggested_and_linked_only_within_one_currency(): void
    {
        $dirhamSavings = $this->account('Rainy day', Account::SAVINGS, 'AED', 0);
        $pay = Brand::factory()->create(['name' => 'Acme Payroll', 'category_id' => Category::factory()->create(['type' => Category::INCOME])->id]);
        $out = $this->spend($this->everyday, 500, '2026-12-15 09:00:00');
        // The same figure arriving in dollars isn't the same money
        app(TransactionService::class)->create(500, $pay->id, '2026-12-15 10:00:00', accountId: $this->dollars->id, direction: Transaction::IN);

        $this->assertSame(0, app(TransferMatcher::class)->suggestions()['count']);

        $in = app(TransactionService::class)->create(500, $pay->id, '2026-12-15 11:00:00', accountId: $dirhamSavings->id, direction: Transaction::IN);
        $suggestions = app(TransferMatcher::class)->suggestions();
        $this->assertSame([$out->id, $in->id], [$suggestions['items'][0]['out']->id, $suggestions['items'][0]['in']->id]);

        // A new leg links to the one waiting in its own currency only
        $transfers = app(TransferService::class);
        $waiting = $transfers->addLeg($this->everyday->id, Transaction::OUT, 250, '2026-12-16 09:00:00');
        $dollarLeg = $transfers->addLeg($this->dollars->id, Transaction::IN, 250, '2026-12-16 10:00:00');
        $this->assertNull(app(TransferMatcher::class)->autoLink($dollarLeg));
        $dirhamLeg = $transfers->addLeg($dirhamSavings->id, Transaction::IN, 250, '2026-12-16 10:00:00');
        $this->assertSame([$waiting->id, $dirhamLeg->id], [app(TransferMatcher::class)->autoLink($dirhamLeg)?->out_transaction_id, Transfer::sole()->in_transaction_id]);
    }

    public function test_the_queries_stay_the_same_however_many_accounts_share_a_currency(): void
    {
        $queries = function (): array {
            app()->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(AccountService::class)->navigation();
            $navigation = count(DB::getQueryLog());
            DB::flushQueryLog();
            app(AccountService::class)->overview();
            $overview = count(DB::getQueryLog());
            DB::flushQueryLog();
            app(Ledger::class)->accountTotals('net_worth', ['2026-10-31', '2026-11-30', null]);
            $monthEnds = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$navigation, $overview, $monthEnds];
        };

        $few = $queries();
        // Six for the balances and what needs a look, one for the euro's rate today
        $this->assertSame(7, $few[0]);

        foreach (['USD', 'EUR', 'USD', 'EUR', 'AED'] as $i => $currency) {
            $account = $this->account("More {$i}", Account::SAVINGS, $currency, 100);
            $this->spend($account, 5, '2026-12-12 10:00:00');
        }

        $this->assertSame($few, $queries());
    }

    private function account(string $name, string $kind, string $currency, float $balance): Account
    {
        $account = Account::factory()->create(['name' => $name, 'kind' => $kind, 'currency' => $currency]);
        BalanceCheck::create(['account_id' => $account->id, 'at' => '2026-10-01 23:59:59', 'balance' => $balance, 'source' => BalanceCheck::TYPED]);

        return $account;
    }

    private function spend(Account $account, float $amount, string $at): Transaction
    {
        return app(TransactionService::class)->create($amount, $this->shop->id, $at, accountId: $account->id);
    }
}
