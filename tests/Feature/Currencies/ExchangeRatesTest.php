<?php

namespace Tests\Feature\Currencies;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Currency\Models\ExchangeRate;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Home\Services\HomeService;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * What another currency is worth in the main one: the main currency itself, the pegs, stored rates (the nearest
 * earlier, else the earliest after), Frankfurter's after the response, and rates typed in Settings. Frankfurter is
 * always faked; every rate and amount is invented.
 */
class ExchangeRatesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Brand $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED', 'hisabi.exchange_rates.url' => 'https://api.frankfurter.app']);
        Http::preventStrayRequests();

        $this->user = User::factory()->create();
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

    public function test_the_main_currency_is_one_and_pegged_ones_are_exact_without_reading_anything(): void
    {
        $rates = app(ExchangeRates::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(1.0, $rates->rate('AED', '2026-12-01'));
        $this->assertSame(3.6725, $rates->rate('USD', '2026-12-01'));
        $this->assertSame(3.6725 / 3.75, $rates->rate('SAR', '2026-12-01'));
        $this->assertSame(3.6725 / 3.64, $rates->rate('QAR', '2026-12-01'));
        $this->assertSame(3.6725 / 0.376, $rates->rate('BHD', '2026-12-01'));
        $this->assertSame(3.6725 / 0.3845, $rates->rate('OMR', '2026-12-01'));
        $this->assertSame(3.6725 / 0.709, $rates->rate('JOD', '2026-12-01'));
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        // 100 dollars are 367.25 dirhams to the fils, and a stored rate never overrides the peg
        $this->assertSame(367.25, $rates->toMain(100, 'USD', '2026-12-01'));
        ExchangeRate::create(['day' => '2026-12-01', 'currency' => 'USD', 'rate' => 3.5, 'source' => ExchangeRate::TYPED]);
        $this->assertSame(3.6725, app(ExchangeRates::class)->rate('USD', '2026-12-01'));
        $this->assertFalse(ExchangeRates::fetchable('USD'));
        $this->assertFalse(ExchangeRates::fetchable('KWD'));
        $this->assertTrue(ExchangeRates::fetchable('EUR'));
    }

    public function test_a_floating_currency_reads_the_nearest_earlier_rate_else_the_earliest_after_else_none(): void
    {
        $this->rate('EUR', '2026-12-01', 4.0);
        $this->rate('EUR', '2026-12-10', 4.2);
        $rates = app(ExchangeRates::class);

        $this->assertSame(4.0, $rates->rate('EUR', '2026-12-01'));
        $this->assertSame(4.0, $rates->rate('EUR', '2026-12-09'));
        $this->assertSame(4.2, $rates->rate('EUR', Carbon::parse('2026-12-10 18:30:00')));
        $this->assertSame(4.2, $rates->rate('EUR', '2027-01-15'));
        // Before the first stored rate, the earliest one
        $this->assertSame(4.0, $rates->rate('EUR', '2026-11-01'));
        $this->assertNull($rates->rate('GBP', '2026-12-05'));
        $this->assertNull($rates->toMain(10, 'GBP', '2026-12-05'));

        // Many days at once, and many currencies on one day, read the same
        $lookup = $rates->lookup(['EUR', 'GBP', 'USD', 'AED']);
        foreach (['2026-11-01', '2026-12-01', '2026-12-09', '2026-12-10', '2027-01-15'] as $day) {
            $this->assertSame($rates->rate('EUR', $day), $lookup('EUR', $day), $day);
        }
        $this->assertNull($lookup('GBP', '2026-12-05'));
        $this->assertSame(3.6725, $lookup('USD', '2026-12-05'));

        $onDay = app(ExchangeRates::class)->ratesOn(['EUR', 'GBP', 'USD', 'AED'], '2026-12-05');
        ksort($onDay);
        $this->assertSame(['AED' => 1.0, 'EUR' => 4.0, 'GBP' => null, 'USD' => 3.6725], $onDay);
        $this->assertSame(42.0, $rates->convert(10, 'EUR', 'AED', '2026-12-12'));
        $this->assertSame(round(100 * 4.2 / 3.6725, 3), $rates->convert(100, 'EUR', 'USD', '2026-12-12'));
    }

    public function test_reading_balances_asks_frankfurter_for_todays_missing_rate_after_the_response_and_fills_what_waited(): void
    {
        // Frankfurter only answers business days; 2026-12-20 (today) is a Sunday, so it has to fall back to Friday's
        Http::fake(['api.frankfurter.app/*' => Http::response(['amount' => 1.0, 'base' => 'USD', 'rates' => [
            '2026-12-11' => ['EUR' => 0.95],
            '2026-12-14' => ['EUR' => 0.94],
            '2026-12-15' => ['EUR' => 0.90],
            '2026-12-16' => ['EUR' => 0.91],
            '2026-12-17' => ['EUR' => 0.915],
            '2026-12-18' => ['EUR' => 0.92],
        ]])]);
        $euro = Account::factory()->create(['name' => 'Euro savings', 'kind' => Account::SAVINGS, 'currency' => 'EUR']);
        BalanceCheck::create(['account_id' => $euro->id, 'at' => '2026-12-01 23:59:59', 'balance' => 500, 'source' => BalanceCheck::TYPED]);
        $bought = Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $euro->id, 'amount' => 20, 'created_at' => '2026-12-15 10:00:00']);

        // No rate for the euro at all yet: left out of the totals, and out of net worth, and asked about
        // (read here, not through a request: the purchase's own day and today are collected onto the one job the
        // response dispatches)
        $this->assertNull($bought->fresh()->base_amount);
        $this->assertSame(['count' => 1, 'items' => [['currency' => 'EUR']]], app(HomeService::class)->getNeedsYou(collect())['no_rate']);
        $this->assertSame(0.0, app(Ledger::class)->spending());

        $this->actingAs($this->user)->getJson('/api/v1/accounts')
            ->assertOk()
            ->assertJsonPath('net_worth', 0)
            ->assertJsonPath('groups.0.accounts.0.shown', 480)
            ->assertJsonPath('groups.0.accounts.0.rate', null)
            ->assertJsonPath('groups.0.accounts.0.balance_main', null);

        // After the response: one series call for both days at once (a 4-day margin before the earliest), each
        // getting its own day's rate, per dollar, the dirham from its peg; Sunday reads Friday's (2026-12-18)
        $purchaseRate = round(3.6725 / 0.90, 10);
        $todayRate = round(3.6725 / 0.92, 10);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.frankfurter.app/2026-12-11..2026-12-20?')
            && $request['from'] === 'USD' && $request['to'] === 'EUR');
        $this->assertCount(1, Http::recorded());
        $this->assertSame($purchaseRate, (float) ExchangeRate::query()->where('day', '2026-12-15')->where('currency', 'EUR')->value('rate'));
        $this->assertSame($todayRate, (float) ExchangeRate::query()->where('day', '2026-12-20')->where('currency', 'EUR')->value('rate'));
        $this->assertSame(ExchangeRate::FETCHED, ExchangeRate::query()->where('day', '2026-12-20')->value('source'));
        $this->assertSame(round(20 * $purchaseRate, 3), $bought->fresh()->base_amount);
        $sent = count(Http::recorded());

        $this->actingAs($this->user)->getJson('/api/v1/accounts')
            ->assertOk()
            ->assertJsonPath('groups.0.accounts.0.rate', $todayRate)
            ->assertJsonPath('groups.0.accounts.0.balance_main', round(480 * $todayRate, 3))
            ->assertJsonPath('net_worth', round(480 * $todayRate, 3));

        // Once a day has its rate, it isn't asked for again
        $this->assertCount($sent, Http::recorded());
        $this->getJson('/api/v1/home')->assertOk()
            ->assertJsonPath('data.needs_you.no_rate', ['count' => 0, 'items' => []])
            ->assertJsonPath('data.month.spent', round(20 * $purchaseRate, 3));
    }

    public function test_a_day_a_failed_fetch_left_without_a_rate_heals_itself_on_a_later_call(): void
    {
        Sleep::fake();
        // One fake for the whole test (a second Http::fake() call doesn't replace the first's rule, only resets
        // what's recorded): Frankfurter is down for the first attempt, then back up for the second
        $failing = true;
        Http::fake(['api.frankfurter.app/*' => function () use (&$failing) {
            return $failing
                ? Http::response('Service Unavailable', 503)
                : Http::response(['amount' => 1.0, 'base' => 'USD', 'rates' => [
                    '2026-06-15' => ['EUR' => 0.90],
                    '2026-12-21' => ['EUR' => 0.92],
                ]]);
        }]);

        $euro = Account::factory()->create(['name' => 'Euro savings', 'kind' => Account::SAVINGS, 'currency' => 'EUR']);
        $bought = Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $euro->id, 'amount' => 20, 'created_at' => '2026-06-15 10:00:00']);

        // A neutral endpoint: nothing here reads balances, so only June's day is on this job, and it fails
        $this->actingAs($this->user)->getJson('/api/v1/currencies')->assertOk();
        $this->assertNull($bought->fresh()->base_amount);
        $this->assertSame(0, ExchangeRate::count());

        // A separate request the next day: drop the first one's stale terminating callback (it would otherwise fire
        // again here, re-dispatching June on its own, since nothing clears a flushed instance's pendingDays) and
        // start the second request with a fresh scoped instance, the way a new process would
        (fn () => $this->terminatingCallbacks = [])->call($this->app);
        app()->forgetScopedInstances();
        Carbon::setTestNow('2026-12-21 10:00:00');
        $failing = false;
        $before = count(Http::recorded());

        // Nothing ever asks for June again on its own (fetchIfMissing only collects a saved row's day or today), so
        // only a balance read's own day is pending; the self-heal sweeps June onto that same call regardless
        $this->actingAs($this->user)->getJson('/api/v1/accounts')->assertOk();

        $this->assertCount($before + 1, Http::recorded());
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.frankfurter.app/2026-06-11..2026-12-21?')
            && $request['from'] === 'USD' && $request['to'] === 'EUR');

        $juneRate = round(3.6725 / 0.90, 10);
        $todayRate = round(3.6725 / 0.92, 10);
        $this->assertSame($juneRate, (float) ExchangeRate::query()->where('day', '2026-06-15')->where('currency', 'EUR')->value('rate'));
        $this->assertSame($todayRate, (float) ExchangeRate::query()->where('day', '2026-12-21')->where('currency', 'EUR')->value('rate'));
        // Rebased to June's own rate, not left on whatever neighbour it would otherwise have kept for good
        $this->assertSame(round(20 * $juneRate, 3), $bought->fresh()->base_amount);
    }

    public function test_a_day_before_frankfurters_first_is_never_asked_for_and_today_still_lands_in_the_same_call(): void
    {
        Http::fake(['api.frankfurter.app/*' => Http::response(['amount' => 1.0, 'base' => 'USD', 'rates' => [
            '2026-12-18' => ['EUR' => 0.92], // Sunday (today) reads Friday's
        ]])]);
        $euro = Account::factory()->create(['name' => 'Euro savings', 'kind' => Account::SAVINGS, 'currency' => 'EUR']);
        Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $euro->id, 'amount' => 10, 'created_at' => '1990-05-01 10:00:00']);

        // A mistyped date (or a stray job payload) that reaches fetch() alongside today never drags the series back
        // with it; today's rate still lands in the one call made
        $this->assertSame(['EUR'], app(ExchangeRates::class)->fetch(['1990-01-01', '2026-12-20']));

        $this->assertCount(1, Http::recorded());
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.frankfurter.app/2026-12-16..2026-12-20?'));
        $this->assertSame(0, ExchangeRate::query()->where('day', '<', '1999-01-04')->count());
        $this->assertSame(round(3.6725 / 0.92, 10), (float) ExchangeRate::query()->where('day', '2026-12-20')->where('currency', 'EUR')->value('rate'));
    }

    public function test_thirty_distinct_past_days_are_fetched_in_one_frankfurter_call_each_with_its_own_rate(): void
    {
        $days = [];

        for ($cursor = Carbon::parse('2026-09-01'); count($days) < 30; $cursor->addDay()) {
            if ($cursor->isWeekday()) {
                $days[] = $cursor->toDateString();
            }
        }

        $rates = [];

        foreach ($days as $index => $day) {
            $rates[$day] = ['EUR' => round(0.80 + $index * 0.001, 4)];
        }

        Http::fake(['api.frankfurter.app/*' => Http::response(['amount' => 1.0, 'base' => 'USD', 'rates' => $rates])]);
        $euro = Account::factory()->create(['name' => 'Euro savings', 'kind' => Account::SAVINGS, 'currency' => 'EUR']);

        $bought = [];

        foreach ($days as $day) {
            $bought[$day] = Transaction::factory()->create([
                'brand_id' => $this->shop->id,
                'account_id' => $euro->id,
                'amount' => 10,
                'created_at' => "{$day} 10:00:00",
            ]);
        }

        foreach ($bought as $transaction) {
            $this->assertNull($transaction->fresh()->base_amount);
        }

        // A neutral endpoint: nothing here reads balances, so only the 30 purchase days are on the one job
        $this->actingAs($this->user)->getJson('/api/v1/currencies')->assertOk();

        $this->assertCount(1, Http::recorded());
        $this->assertSame(30, ExchangeRate::query()->where('currency', 'EUR')->count());

        foreach ($days as $day) {
            $rate = round(3.6725 / $rates[$day]['EUR'], 10);
            $this->assertSame($rate, (float) ExchangeRate::query()->where('day', $day)->where('currency', 'EUR')->value('rate'), $day);
            $this->assertSame(round(10 * $rate, 3), $bought[$day]->fresh()->base_amount, $day);
        }
    }

    public function test_a_failed_fetch_is_logged_without_amounts_and_the_last_rate_keeps_being_used(): void
    {
        Sleep::fake();
        Http::fake(['api.frankfurter.app/*' => Http::response('Service Unavailable', 503)]);
        Log::spy();
        $euro = Account::factory()->create(['name' => 'Euro savings', 'kind' => Account::SAVINGS, 'currency' => 'EUR']);
        BalanceCheck::create(['account_id' => $euro->id, 'at' => '2026-12-01 23:59:59', 'balance' => 500, 'source' => BalanceCheck::TYPED]);
        $this->rate('EUR', '2026-12-01', 4.0);

        $this->actingAs($this->user)->getJson('/api/v1/accounts')
            ->assertOk()
            ->assertJsonPath('groups.0.accounts.0.rate', 4)
            ->assertJsonPath('net_worth', 2000);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/2026-12-16..2026-12-20?'));
        $this->assertSame(0, ExchangeRate::query()->where('day', '2026-12-20')->count());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'Exchange rates could not be fetched'
            && array_keys($context) === ['days', 'currencies', 'status']
            && $context['days'] === ['2026-12-20'] && $context['currencies'] === ['EUR'] && $context['status'] === 503);

        // Asked once an hour at most, however many pages read balances meanwhile
        $sent = count(Http::recorded());
        $this->actingAs($this->user)->getJson('/api/v1/accounts')->assertOk();
        app()->forgetScopedInstances();
        $this->actingAs($this->user)->getJson('/api/v1/accounts')->assertOk();
        $this->assertCount($sent, Http::recorded());
    }

    public function test_a_connection_failure_is_logged_too_and_never_reaches_the_page(): void
    {
        Sleep::fake();
        Http::fake(['api.frankfurter.app/*' => Http::failedConnection()]);
        Log::spy();
        $euro = Account::factory()->create(['name' => 'Euro savings', 'kind' => Account::SAVINGS, 'currency' => 'EUR']);

        $this->actingAs($this->user)->getJson('/api/v1/accounts')->assertOk()->assertJsonPath('groups.0.accounts.0.rate', null);

        $this->assertSame(0, ExchangeRate::count());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'Exchange rates could not be fetched'
            && array_keys($context) === ['days', 'currencies', 'error'] && $context['days'] === ['2026-12-20']);
        $this->assertNotNull($euro->fresh());
    }

    public function test_a_main_currency_frankfurter_has_is_divided_out_from_its_answer(): void
    {
        config(['hisabi.currency' => 'EUR']);
        Http::fake(['api.frankfurter.app/*' => Http::response(['amount' => 1.0, 'base' => 'USD', 'rates' => ['2026-12-18' => ['EUR' => 0.9, 'GBP' => 0.75]]])]);
        Account::factory()->create(['name' => 'London', 'currency' => 'GBP']);
        Account::factory()->create(['name' => 'Dollars', 'currency' => 'USD']);

        $this->assertSame(['GBP', 'USD'], app(ExchangeRates::class)->fetch(['2026-12-18']));

        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.frankfurter.app/2026-12-14..2026-12-18?')
            && $request['to'] === 'GBP,EUR');
        $this->assertSame(round(0.9 / 0.75, 10), (float) ExchangeRate::query()->where('currency', 'GBP')->value('rate'));
        $this->assertSame(0.9, (float) ExchangeRate::query()->where('currency', 'USD')->value('rate'));
    }

    public function test_the_currencies_an_account_can_be_in_start_with_the_main_one(): void
    {
        $response = $this->actingAs($this->user)->getJson('/api/v1/currencies')->assertOk()
            ->assertJsonPath('main', 'AED')
            ->assertJsonPath('typed', []);

        $options = $response->json('options');
        $this->assertSame(['AED', 'USD', 'EUR', 'GBP'], array_slice($options, 0, 4));
        foreach (['SAR', 'QAR', 'BHD', 'OMR', 'JOD', 'JPY', 'INR', 'KWD'] as $currency) {
            $this->assertContains($currency, $options);
        }
        $this->assertSame(count($options), count(array_unique($options)));

        $this->getJson('/api/v1/currencies')->assertOk();
        auth()->logout();
        $this->getJson('/api/v1/currencies')->assertUnauthorized();
        $this->putJson('/api/v1/exchange-rates/KWD', ['rate' => 12])->assertUnauthorized();
    }

    public function test_a_rate_typed_in_settings_counts_from_today_and_fills_what_waited_for_one(): void
    {
        $dinars = Account::factory()->create(['name' => 'Kuwait cash', 'kind' => Account::CASH, 'currency' => 'KWD']);
        BalanceCheck::create(['account_id' => $dinars->id, 'at' => '2026-12-01 23:59:59', 'balance' => 100, 'source' => BalanceCheck::TYPED]);
        $spent = Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $dinars->id, 'amount' => 10, 'created_at' => '2026-12-10 10:00:00']);
        // Frankfurter doesn't have the dinar, so nothing is ever asked for it
        $this->assertNull($spent->fresh()->base_amount);

        $this->actingAs($this->user)->putJson('/api/v1/exchange-rates/kwd', ['rate' => 12])
            ->assertOk()
            ->assertJsonPath('rate', ['currency' => 'KWD', 'rate' => 12, 'day' => '2026-12-20'])
            ->assertJsonPath('typed', [['currency' => 'KWD', 'rate' => 12, 'day' => '2026-12-20']])
            ->assertJsonPath('main', 'AED');

        // Its only rate: the days before it read it too
        $this->assertSame(120.0, $spent->fresh()->base_amount);
        $this->assertSame(ExchangeRate::TYPED, ExchangeRate::sole()->source);
        $this->getJson('/api/v1/currencies')->assertJsonPath('typed', [['currency' => 'KWD', 'rate' => 12, 'day' => '2026-12-20']]);
        $this->getJson('/api/v1/accounts')->assertJsonPath('net_worth', 1080)->assertJsonPath('groups.0.accounts.0.rate', 12);

        // Typed again today, it updates that row in place and rebases what it governs: not just what waited
        $this->putJson('/api/v1/exchange-rates/KWD', ['rate' => 12.25])->assertOk();
        $this->assertSame(12.25, ExchangeRate::sole()->rate);
        $this->assertSame(122.5, $spent->fresh()->base_amount);

        // Corrected again from a later day, the row it already has is updated (same day), not a second one added
        Carbon::setTestNow('2026-12-22 09:00:00');
        $this->putJson('/api/v1/exchange-rates/KWD', ['rate' => 12.5])
            ->assertOk()
            ->assertJsonPath('rate', ['currency' => 'KWD', 'rate' => 12.5, 'day' => '2026-12-20']);
        $this->assertSame(1, ExchangeRate::count());
        $this->assertSame('2026-12-20', ExchangeRate::sole()->day);
        $this->assertSame(125.0, $spent->fresh()->base_amount);

        foreach ([
            ['AED', ['rate' => 1], 'currency'],
            ['USD', ['rate' => 3.7], 'currency'],
            ['XYZ', ['rate' => 1], 'currency'],
            ['KWD', ['rate' => 0], 'rate'],
            ['KWD', ['rate' => 'twelve'], 'rate'],
            ['KWD', [], 'rate'],
        ] as [$currency, $body, $field]) {
            $this->putJson("/api/v1/exchange-rates/{$currency}", $body)->assertUnprocessable()->assertJsonValidationErrors([$field]);
        }

        $this->assertSame(1, ExchangeRate::count());
    }

    public function test_an_account_takes_a_currency_and_keeps_it_once_it_has_transactions(): void
    {
        $id = $this->actingAs($this->user)->postJson('/api/v1/accounts', ['name' => 'Brokerage', 'kind' => 'investment', 'currency' => 'USD', 'balance' => 1000])
            ->assertCreated()
            ->assertJsonPath('account.currency', 'USD')
            ->assertJsonPath('account.shown', 1000)
            ->assertJsonPath('account.rate', 3.6725)
            ->assertJsonPath('account.balance_main', 3672.5)
            ->json('account.id');

        $this->postJson('/api/v1/accounts', ['name' => 'Wallet', 'kind' => 'cash'])->assertCreated()->assertJsonPath('account.currency', 'AED');
        $this->postJson('/api/v1/accounts', ['name' => 'Odd', 'kind' => 'cash', 'currency' => 'XYZ'])->assertUnprocessable()->assertJsonValidationErrors(['currency']);

        // No transactions yet: it can still change
        $this->putJson("/api/v1/accounts/{$id}", ['currency' => 'SAR'])->assertOk()->assertJsonPath('account.currency', 'SAR');

        Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $id, 'amount' => 10, 'created_at' => '2026-12-18 10:00:00']);

        $this->putJson("/api/v1/accounts/{$id}", ['currency' => 'USD'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['currency' => 'Brokerage has transactions in SAR, so its currency stays. Add a new account for USD.']);
        // The same currency, or none of it, is fine
        $this->putJson("/api/v1/accounts/{$id}", ['currency' => 'SAR', 'name' => 'Broker'])->assertOk()->assertJsonPath('account.name', 'Broker');
        $this->assertSame('SAR', Account::query()->findOrFail($id)->currency);
    }

    private function rate(string $currency, string $day, float $rate, string $source = ExchangeRate::FETCHED): void
    {
        ExchangeRate::create(['day' => $day, 'currency' => $currency, 'rate' => $rate, 'source' => $source]);
        app(ExchangeRates::class)->forgetRates();
    }
}
