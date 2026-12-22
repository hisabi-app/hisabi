<?php

namespace Tests\Feature\Currencies;

use App\Contracts\SmsTransactionProcessor;
use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Account\Services\AccountService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Currency\Jobs\FetchExchangeRates;
use App\Domains\Currency\Models\ExchangeRate;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\TransactionService;
use App\Domains\Transfer\Models\Transfer;
use App\Domains\Transfer\Services\TransferService;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * base_amount, each transaction's amount in the main currency, written on every path that makes a transaction or
 * changes its amount, account or day: by hand, from an SMS, a refund, transfers, a bulk move, a number given, and
 * "Add the difference". Dollars are pegged to the dirham (3.6725), euros read the stored rates. Invented amounts.
 */
class BaseAmountTest extends TestCase
{
    use RefreshDatabase;

    private const PEG = 3.6725;

    private User $user;
    private Account $everyday;
    private Account $dollars;
    private Account $euros;
    private Brand $shop;
    private Brand $employer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);
        Http::preventStrayRequests();
        Bus::fake([FetchExchangeRates::class]);

        $this->user = User::factory()->create();
        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT, 'numbers' => ['4821']]);
        $this->dollars = Account::factory()->create(['name' => 'Dollar account', 'kind' => Account::CURRENT, 'currency' => 'USD', 'numbers' => ['7777']]);
        $this->euros = Account::factory()->create(['name' => 'Euro savings', 'kind' => Account::SAVINGS, 'currency' => 'EUR']);
        ExchangeRate::create(['day' => '2026-12-01', 'currency' => 'EUR', 'rate' => 4.0, 'source' => ExchangeRate::FETCHED]);
        ExchangeRate::create(['day' => '2026-12-10', 'currency' => 'EUR', 'rate' => 4.25, 'source' => ExchangeRate::FETCHED]);

        $this->shop = Brand::factory()->create([
            'name' => 'Corner Shop',
            'category_id' => Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES])->id,
        ]);
        $this->employer = Brand::factory()->create([
            'name' => 'Acme Payroll',
            'category_id' => Category::factory()->create(['name' => 'Pay', 'type' => Category::INCOME])->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_by_hand_it_is_the_amount_itself_in_the_main_currency_and_at_the_days_rate_in_another(): void
    {
        $this->actingAs($this->user);
        $none = $this->add(['amount' => 45.5]);
        $main = $this->add(['amount' => 45.5, 'account_id' => $this->everyday->id]);
        $dollar = $this->add(['amount' => 100, 'account_id' => $this->dollars->id]);
        $euro = $this->add(['amount' => 10, 'account_id' => $this->euros->id, 'created_at' => '2026-12-05']);

        $this->assertSame([45.5, 45.5, 367.25, 40.0], [$none->base_amount, $main->base_amount, $dollar->base_amount, $euro->base_amount]);
        $this->postJson('/api/v1/transactions', ['amount' => 100, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-19', 'account_id' => $this->dollars->id])
            ->assertCreated()
            ->assertJsonPath('transaction.amount', 100)
            ->assertJsonPath('transaction.base_amount', 367.25)
            ->assertJsonPath('transaction.account.currency', 'USD');
        // The euro has no rate of its own on the 5th, so that day's is asked for after the response
        Bus::assertDispatchedAfterResponse(FetchExchangeRates::class, fn (FetchExchangeRates $job) => in_array('2026-12-05', $job->days, true));
    }

    public function test_an_edit_to_the_amount_account_or_day_works_it_out_again(): void
    {
        $this->actingAs($this->user);
        $transaction = $this->add(['amount' => 100, 'account_id' => $this->dollars->id]);

        // As Edit sends it: every field, the account only when it changes
        $edit = fn (array $changes) => $this->putJson("/api/v1/transactions/{$transaction->id}", [
            'amount' => 200, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-18', ...$changes,
        ])->assertOk();

        $edit([])->assertJsonPath('transaction.base_amount', 734.5);
        $edit(['account_id' => $this->everyday->id])->assertJsonPath('transaction.base_amount', 200);
        $edit(['account_id' => $this->euros->id])->assertJsonPath('transaction.base_amount', 850);
        $edit(['created_at' => '2026-12-04'])->assertJsonPath('transaction.base_amount', 800);
        // A note alone leaves it
        $edit(['created_at' => '2026-12-04', 'note' => 'Weekly shop'])->assertJsonPath('transaction.base_amount', 800);
    }

    public function test_a_refund_is_stored_negative_in_both(): void
    {
        $refund = app(TransactionService::class)->create(amount: 10, brandId: $this->shop->id, createdAt: '2026-12-18', accountId: $this->dollars->id, direction: Transaction::IN);

        $this->assertSame([-10.0, -36.725], [$refund->amount, $refund->base_amount]);
    }

    public function test_an_sms_in_the_main_currency_is_kept_off_an_account_in_another(): void
    {
        // B5: written in AED, so it's never read as the dollar account's own (it would count 3.67x over); it
        // lands on no account instead, at the amount itself, with no check
        $sms = app(SmsTransactionProcessor::class)->process('Purchase of AED 47.35 with Debit Card ending 7777 at CORNER BAKERY LL, DUBAI.', '2026-12-18 10:15:00')->first();
        $main = app(SmsTransactionProcessor::class)->process('Purchase of AED 12.00 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI.', '2026-12-18 11:00:00')->first();

        $this->assertSame([null, 47.35, 47.35], [$sms->transaction->account_id, $sms->transaction->amount, $sms->transaction->fresh()->base_amount]);
        $this->assertSame(0, BalanceCheck::query()->count());
        $this->assertSame(12.0, $main->transaction->fresh()->base_amount);
    }

    public function test_a_balance_phrase_is_never_read_onto_an_account_in_another_currency(): void
    {
        $this->actingAs($this->user);
        $sms = app(SmsTransactionProcessor::class)->process(
            'Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.',
            '2026-12-18 10:15:00',
        )->first();

        $this->assertSame($this->everyday->id, $sms->transaction->account_id);
        $this->assertSame(1, BalanceCheck::query()->count());

        // B5: moved onto the dollar account by hand; the balance it carries is in AED, so it's never read there
        $this->putJson('/api/v1/transactions/account', ['ids' => [$sms->transaction->id], 'account_id' => $this->dollars->id])->assertOk();

        $this->assertSame(0, BalanceCheck::query()->count());
    }

    public function test_moving_many_at_once_follows_the_new_accounts_currency(): void
    {
        $this->actingAs($this->user);
        $moving = collect([$this->add(['amount' => 10]), $this->add(['amount' => 20, 'account_id' => $this->everyday->id])]);

        $this->putJson('/api/v1/transactions/account', ['ids' => $moving->pluck('id')->all(), 'account_id' => $this->dollars->id])
            ->assertOk()
            ->assertJsonPath('transactions.0.base_amount', 36.725)
            ->assertJsonPath('transactions.1.base_amount', 73.45);
        $this->putJson('/api/v1/transactions/account', ['ids' => $moving->pluck('id')->all(), 'account_id' => null])->assertOk();
        $this->assertSame([10.0, 20.0], $moving->map(fn (Transaction $transaction) => $transaction->fresh()->base_amount)->all());
    }

    public function test_giving_a_number_never_moves_an_sms_onto_an_account_in_another_currency(): void
    {
        $this->actingAs($this->user);

        // An SMS for a number no account has lands on none; giving the number to a foreign-currency account (B5)
        // still moves nothing onto it, unlike a main-currency one
        $sms = app(SmsTransactionProcessor::class)->process('Purchase of AED 47.35 with Debit Card ending 5555 at CORNER BAKERY LL, DUBAI.', '2026-12-18 10:15:00')->first();
        $this->assertSame(47.35, $sms->transaction->fresh()->base_amount);
        $this->postJson("/api/v1/accounts/{$this->dollars->id}/numbers", ['number' => '5555'])->assertOk();
        $this->assertSame([null, 47.35], [$sms->transaction->fresh()->account_id, $sms->transaction->fresh()->base_amount]);

        $this->postJson("/api/v1/accounts/{$this->everyday->id}/numbers", ['number' => '6666'])->assertOk();
        $other = app(SmsTransactionProcessor::class)->process('Purchase of AED 15.00 with Debit Card ending 6666 at CORNER BAKERY LL, DUBAI.', '2026-12-18 10:20:00')->first();
        $this->assertSame([$this->everyday->id, 15.0], [$other->transaction->account_id, $other->transaction->fresh()->base_amount]);
    }

    public function test_deleting_the_only_foreign_account_then_moving_its_rows_onto_a_main_currency_account_still_converts_them(): void
    {
        $this->actingAs($this->user);
        $euroRow = $this->add(['amount' => 100, 'account_id' => $this->euros->id, 'created_at' => '2026-12-10']);
        $this->assertSame(425.0, $euroRow->base_amount);

        // No account is foreign any more: a hasForeignAccounts()/isInMainCurrency() guard on the refresh call
        // itself (rather than inside ExchangeRates::refresh()) left rows moved here with a stale base_amount (B4)
        app(AccountService::class)->delete($this->dollars->id);
        app(AccountService::class)->delete($this->euros->id);
        $this->assertSame(425.0, $euroRow->fresh()->base_amount);

        $this->putJson('/api/v1/transactions/account', ['ids' => [$euroRow->id], 'account_id' => $this->everyday->id])
            ->assertOk()
            ->assertJsonPath('transactions.0.base_amount', 100);

        // And by giving a number: an SMS-made row with no account yet, moved onto the same main-currency account
        $sms = app(SmsTransactionProcessor::class)->process('Purchase of AED 55.00 with Debit Card ending 9999 at CORNER BAKERY LL, DUBAI.', '2026-12-18 10:15:00')->first();
        $this->postJson("/api/v1/accounts/{$this->everyday->id}/numbers", ['number' => '9999'])->assertOk();
        $this->assertSame([$this->everyday->id, 55.0], [$sms->transaction->fresh()->account_id, $sms->transaction->fresh()->base_amount]);
    }

    public function test_a_transfer_between_two_currencies_counts_each_side_in_the_main_currency(): void
    {
        $this->actingAs($this->user)->postJson('/api/v1/transfers', [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => $this->dollars->id,
            'amount' => 367.25,
            'received_amount' => 100,
            'created_at' => '2026-12-18',
        ])->assertCreated()
            ->assertJsonPath('transactions.0.transfer.amount', 367.25)
            ->assertJsonPath('transactions.0.transfer.received_amount', 100)
            ->assertJsonPath('transactions.0.transfer.to.currency', 'USD');

        $transfer = Transfer::sole();
        $this->assertSame([367.25, 367.25], [$transfer->outTransaction->base_amount, $transfer->inTransaction->base_amount]);
        $this->assertSame(100.0, $transfer->inTransaction->amount);

        // Changed as a transfer: each leg in its own account's currency
        $this->putJson("/api/v1/transfers/{$transfer->id}", [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => $this->euros->id,
            'amount' => 425,
            'received_amount' => 100,
            'created_at' => '2026-12-18',
        ])->assertOk();
        $transfer->refresh();
        $this->assertSame([425.0, 425.0], [$transfer->outTransaction->base_amount, $transfer->inTransaction->base_amount]);
    }

    public function test_linking_and_settling_keep_each_leg_in_its_accounts_currency(): void
    {
        $out = $this->add(['amount' => 367.25, 'account_id' => $this->everyday->id, 'created_at' => '2026-12-12']);
        $in = $this->add(['amount' => 100, 'account_id' => $this->dollars->id, 'brand_id' => $this->employer->id, 'direction' => Transaction::IN, 'created_at' => '2026-12-12']);

        $transfer = app(TransferService::class)->link($out->id, $in->id);
        $this->assertSame([367.25, 367.25], [$transfer->outTransaction->base_amount, $transfer->inTransaction->base_amount]);

        // Where a waiting leg went, on an account in another currency: its other side at the day's rate
        $waiting = app(TransferService::class)->addLeg($this->euros->id, Transaction::OUT, 100, '2026-12-14 09:00:00');
        [$fromEuros, $toDollars] = app(TransferService::class)->settle($waiting->id, accountId: $this->dollars->id)->all();
        $this->assertSame([100.0, 425.0], [$fromEuros->amount, $fromEuros->base_amount]);
        $this->assertSame([$this->dollars->id, round(425 / self::PEG, 3), 425.0], [$toDollars->account_id, $toDollars->amount, $toDollars->base_amount]);
    }

    public function test_add_the_difference_on_an_account_in_another_currency(): void
    {
        BalanceCheck::create(['account_id' => $this->dollars->id, 'at' => '2026-12-01 23:59:59', 'balance' => 1000, 'source' => BalanceCheck::TYPED]);
        $this->add(['amount' => 50, 'account_id' => $this->dollars->id, 'created_at' => '2026-12-05 10:00:00']);
        $check = BalanceCheck::create(['account_id' => $this->dollars->id, 'at' => '2026-12-10 23:59:59', 'balance' => 940, 'source' => BalanceCheck::TYPED]);

        $this->actingAs($this->user)->postJson("/api/v1/balance-checks/{$check->id}/difference", ['difference' => -10])
            ->assertCreated()
            ->assertJsonPath('transaction.amount', 10)
            ->assertJsonPath('transaction.base_amount', 36.725)
            ->assertJsonPath('account.shown', 940)
            ->assertJsonPath('account.balance_main', 3452.15);
    }

    private function add(array $attributes): Transaction
    {
        return app(TransactionService::class)->create(
            amount: $attributes['amount'],
            brandId: $attributes['brand_id'] ?? $this->shop->id,
            createdAt: $attributes['created_at'] ?? '2026-12-18 10:00:00',
            accountId: $attributes['account_id'] ?? null,
            direction: $attributes['direction'] ?? null,
        );
    }
}
