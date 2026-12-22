<?php

namespace Tests\Feature\Accounts;

use App\BusinessLogic\SmsBalances;
use App\Contracts\SmsTransactionProcessor;
use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Account\Services\AccountService;
use App\Domains\Account\Services\BalanceReader;
use App\Domains\Brand\Models\Brand;
use App\Domains\Sms\Models\Sms;
use App\Domains\Sms\Services\SmsService;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Balances read from bank SMS (hisabi.sms_balances) as balance checks, in the banks' real formats with made-up
 * merchants, numbers and balances.
 */
class SmsBalancesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 18:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_each_banks_balance_phrase_is_read(): void
    {
        $messages = [
            'NBD debit card' => ['Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.', 'balance', 3210.40],
            'NBD funds transfer' => ['Funds Transfer of AED 2,340.00 has been made using your Debit Card ending 4821 at SAMPLE EXCHANGE. Your current balance is AED 880.15.', 'balance', 880.15],
            'NBD cash withdrawal' => ['Cash Withdrawal of AED 430.00 with Debit Card ending 4821 at SAMPLE BANK ATM, DUBAI. Avl Bal is AED 2,550.00.', 'balance', 2550],
            'NBD credit card' => ['Payment of AED 38.7 to someBrand with Credit Card ending 9048. Avl Cr. Limit is AED 53,750.64.', 'available', 53750.64],
            'ADCB credit card' => ['Credit Card XX9076 was used for AED310.00 on 12/03/2026 18:42:05 at Sunrise Telecom (S, 800111-AE. Available limit  AED8400.00', 'available', 8400],
            'ADCB foreign fee' => ['Credit Card XXX9076 used for AED18.49 (+2.99% foreign txn fee) on 21/03/2026 07:15:33 at STREAMBOX*PREMIUM,SAN JOSE-US. Avl. Cr.limit AED8381.51', 'available', 8381.51],
            'ADCB with is' => ['Credit Card XXX9076 used for AED18.49 on 21/03/2026 07:15:33 at SAMPLE SHOP,DUBAI-AE. Avl. Cr.limit is AED8,362.02', 'available', 8362.02],
            'Emirates Islamic' => ["Credit Card Purchase\nCard Ending: 3307\nAt: Example Store, Dubai\nAmount: AED 61.85\nDate: 08/04/2026, 14:05\nAvailable Limit: AED 9,935.80", 'available', 9935.80],
            'DIB purchase' => ['Online Purchase of AED 245.30 from a/c no. 002-100-4567***-02 on 16-APR-2026 09:12 from Example Pay, 800 12345. Available balance is AED 5,120.00', 'balance', 5120],
            'DIB salary, no currency' => ['Salary amount of AED  18,750.00 credited to your A/C no. 002-100-4567***-02 on 25-APR-2026. Available balance is  23,870.00', 'balance', 23870],
            'FAB credit' => ['An amount of AED 6.40 has been credited to your FAB account XXXX1234 on 30/04/2026 .Your balance is AED 10,006.40', 'balance', 10006.40],
            'FAB remittance' => ["Inward Remittance \nAccount XXXX1234 \nDate 30/04/2026 \nCredit  \nAED 430.00\nBalance AED 10,430.00", 'balance', 10430],
            'another bank, lower case' => ['Dear Customer, AED 1,850.00 has been credited to your account 012XXX34XXX56 towards instant transfer. The available balance is AED 4,760.00.', 'balance', 4760],
            'NBD account credit' => ['AED 9,876.54 has been credited to account 101XXX12XXX01. Current balance is AED 12,345.67. Credits post cut-offs will be available next day.', 'balance', 12345.67],
            'NBD transfer in' => ['AED 500.00 has been transferred to your account 101XXX12XXX01. The available balance is AED 2,345.67.', 'balance', 2345.67],
            'NBD telegraphic transfer' => ['AED 700.00 has been deducted from your account  101XXX12XXX01 for issuance of Telegraphic Transfer. The available balance is AED 3,456.78.', 'balance', 3456.78],
            'NBD direct debit' => ['AED 2,310.00 has been debited from your account no. 101XXX12XXX01 DDR-1234XXX56XXX-78. The available balance is AED 4,567.89.', 'balance', 4567.89],
            'Emirates Islamic refund' => ['Dear Customer, Amount of AED 63.40 from Amazon Retail has been credited to your card ending 1234. Available Limit is AED 9,412.35.', 'available', 9412.35],
            'DIB inward transfer' => ['AED 1,250.00 has been credited to your a/c 002-100-4567XXX-02 as INWARD UAE FUNDS TRANSFER IPI. Available balance is  21,904.18', 'balance', 21904.18],
        ];

        foreach ($messages as $bank => [$message, $kind, $amount]) {
            $this->assertSame(['kind' => $kind, 'amount' => (float) $amount], SmsBalances::read($message), $bank);
        }

        // A card payment from the app says nothing about the balance
        $this->assertNull(SmsBalances::read('CREDIT CARD PAYMENT for 5xxxxxxxxxxx3390 via MOBAPP of AED 640.00 was debited from 11/03/2026 08:30.'));
    }

    public function test_a_phrase_that_is_not_valid_regex_is_skipped(): void
    {
        config(['hisabi.sms_balances' => ['Avl Balance (is AED {balance}', 'Avl Balance is AED {balance}', 'no placeholder here']]);

        $this->assertSame(['kind' => 'balance', 'amount' => 3210.4], SmsBalances::read('Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.'));
    }

    public function test_a_purchase_on_an_account_gives_a_check_right_after_its_transaction(): void
    {
        $everyday = Account::factory()->create(['name' => 'Everyday', 'numbers' => ['4821']]);

        app(SmsTransactionProcessor::class)->process('Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.', '2026-12-18 10:15:00');

        $sms = Sms::sole();
        $check = BalanceCheck::sole();
        $this->assertSame(BalanceCheck::SMS, $check->source);
        $this->assertSame($everyday->id, $check->account_id);
        $this->assertSame($sms->id, $check->sms_id);
        $this->assertSame($sms->transaction_id, $check->transaction_id);
        $this->assertSame('2026-12-18 10:15:00', $check->at->format('Y-m-d H:i:s'));
        $this->assertSame(3210.4, $check->balance);
        $this->assertNull($check->meta);

        // The balance is now the bank's
        $this->assertSame(3210.4, app(AccountService::class)->find($everyday->id)->shown());
    }

    public function test_a_synced_sms_gives_its_check_too(): void
    {
        $everyday = Account::factory()->create(['numbers' => ['4821']]);
        $token = User::factory()->create()->createToken('mac', ['sms:sync'])->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/sms/sync', ['messages' => [[
            'guid' => 'guid-1',
            'sender' => 'BANK',
            'received_at' => '2026-12-18T10:15:00+04:00',
            'text' => 'Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.',
        ]]])->assertOk();

        $this->assertSame([$everyday->id, 3210.4], [BalanceCheck::sole()->account_id, BalanceCheck::sole()->balance]);
    }

    public function test_a_cards_available_limit_gives_what_is_owed_when_the_card_has_a_limit(): void
    {
        $card = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD, 'numbers' => ['3307'], 'credit_limit' => 10000]);

        app(SmsTransactionProcessor::class)->process("Credit Card Purchase\nCard Ending: 3307\nAt: Example Store, Dubai\nAmount: AED 61.85\nDate: 08/04/2026, 14:05\nAvailable Limit: AED 9,935.80");

        $check = BalanceCheck::sole();
        $this->assertSame($card->id, $check->account_id);
        // Owed: the limit less what's available
        $this->assertSame(64.2, $check->balance);
        // B6: the limit it was read against, kept for a later credit_limit change to read it right (reread())
        $this->assertSame(['available' => 9935.8, 'limit' => 10000], $check->meta);
    }

    public function test_a_card_without_a_limit_gets_no_check_from_its_available_limit(): void
    {
        Account::factory()->create(['kind' => Account::CREDIT_CARD, 'numbers' => ['3307']]);

        app(SmsTransactionProcessor::class)->process("Credit Card Purchase\nCard Ending: 3307\nAt: Example Store, Dubai\nAmount: AED 61.85\nDate: 08/04/2026, 14:05\nAvailable Limit: AED 9,935.80");

        $this->assertSame(1, Transaction::count());
        $this->assertSame(0, BalanceCheck::count());

        // Given its limit, reading the stored SMS again finds it
        Account::sole()->update(['credit_limit' => 10000]);
        $this->artisan('hisabi:accounts:read-balances')->expectsOutput('Added 1 balance check from stored SMS.')->assertSuccessful();
        $this->assertSame(64.2, BalanceCheck::sole()->balance);
    }

    public function test_a_transfer_leg_sms_gives_a_check_on_its_own_account(): void
    {
        $fab = Account::factory()->create(['name' => 'FAB Savings', 'kind' => Account::SAVINGS, 'numbers' => ['1234']]);

        app(SmsTransactionProcessor::class)->process('An amount of AED 6.40 has been credited to your FAB account XXXX1234 on 30/04/2026 .Your balance is AED 10,006.40');

        $leg = Transaction::sole();
        $this->assertSame(Transaction::TRANSFER, $leg->kind);
        $this->assertSame([$fab->id, $leg->id, 10006.4], [BalanceCheck::sole()->account_id, BalanceCheck::sole()->transaction_id, BalanceCheck::sole()->balance]);
    }

    public function test_an_sms_on_no_account_gives_a_check_once_its_number_is_given(): void
    {
        $everyday = Account::factory()->create(['name' => 'Everyday', 'numbers' => ['1290']]);

        app(SmsTransactionProcessor::class)->process('Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.', '2026-12-18 10:15:00');
        $this->assertNull(Transaction::sole()->account_id);
        $this->assertSame(0, BalanceCheck::count());

        $this->actingAs(User::factory()->create())
            ->postJson("/api/v1/accounts/{$everyday->id}/numbers", ['number' => '4821'])
            ->assertOk();

        $check = BalanceCheck::sole();
        $this->assertSame([$everyday->id, Transaction::sole()->id, 3210.4], [$check->account_id, $check->transaction_id, $check->balance]);
    }

    public function test_putting_past_transactions_on_an_account_reads_their_balances_and_leaves_them_as_they_were(): void
    {
        foreach (['47.35' => '3,210.40', '12.00' => '3,198.40'] as $amount => $balance) {
            app(SmsTransactionProcessor::class)->process("Purchase of AED {$amount} with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED {$balance}.", '2026-12-18 10:15:00');
        }
        $everyday = Account::factory()->create(['name' => 'Everyday', 'numbers' => ['4821']]);
        $before = $this->transactions();

        $this->actingAs(User::factory()->create())->postJson("/api/v1/accounts/{$everyday->id}/past")->assertOk();

        $this->assertSame([3210.4, 3198.4], BalanceCheck::query()->orderBy('id')->pluck('balance')->all());
        // Only moved onto the account: nothing else about them changes
        $this->assertEquals(
            array_map(fn (array $row) => [...$row, 'account_id' => $everyday->id], $before),
            array_map(fn (array $row) => [...$row, 'updated_at' => $before[0]['updated_at']], $this->transactions()),
        );
    }

    public function test_reading_the_same_sms_again_never_adds_a_second_check(): void
    {
        Account::factory()->create(['numbers' => ['4821']]);
        $message = 'Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.';

        app(SmsService::class)->create($message, '2026-12-18');
        // Pasted again: already added
        $this->assertTrue((bool) app(SmsService::class)->create($message, '2026-12-18')->sole()->getAttribute('already_added'));

        $this->artisan('hisabi:accounts:read-balances')->expectsOutput('Added 0 balance checks from stored SMS.')->assertSuccessful();
        $this->artisan('hisabi:accounts:read-balances')->expectsOutput('Added 0 balance checks from stored SMS.')->assertSuccessful();
        app(BalanceReader::class)->follow([Transaction::sole()->id]);

        $this->assertSame(1, BalanceCheck::count());
        $this->assertSame(1, Transaction::count());
    }

    public function test_pasting_a_message_stored_before_balances_were_read_adds_its_check(): void
    {
        $everyday = Account::factory()->create(['numbers' => ['4821']]);
        $message = 'Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.';
        $this->storedBeforeBalances($everyday, $message, 47.35, '2026-12-18 10:15:00');

        app(SmsService::class)->create($message, '2026-12-18');

        $this->assertSame(3210.4, BalanceCheck::sole()->balance);
        $this->assertSame(1, Transaction::count());
    }

    public function test_the_command_reads_one_account_or_every_one_and_never_touches_the_transactions(): void
    {
        $everyday = Account::factory()->create(['name' => 'Everyday', 'numbers' => ['4821']]);
        $dib = Account::factory()->create(['name' => 'DIB Current', 'numbers' => ['4567']]);
        $this->storedBeforeBalances($everyday, 'Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.', 47.35, '2026-12-18 10:15:00');
        $this->storedBeforeBalances($everyday, 'Purchase of AED 12.00 with Debit Card ending 4821 at SUNRISE FLORIST, DUBAI. Avl Balance is AED 3,198.40.', 12, '2026-12-18 11:00:00');
        $this->storedBeforeBalances($dib, 'Online Purchase of AED 245.30 from a/c no. 002-100-4567***-02 on 16-APR-2026 09:12 from Example Pay, 800 12345. Available balance is AED 5,120.00', 245.3, '2026-04-16 09:12:00');
        // No balance in it, and one on no account
        $this->storedBeforeBalances($everyday, 'CREDIT CARD PAYMENT for 5xxxxxxxxxxx3390 via MOBAPP of AED 640.00 was debited from 11/03/2026 08:30.', 640, '2026-03-11 08:30:00');
        $this->storedBeforeBalances(null, 'Purchase of AED 9.00 with Debit Card ending 7777 at SAMPLE CAFE, DUBAI. Avl Balance is AED 100.00.', 9, '2026-12-18 12:00:00');
        $before = $this->transactions();

        $this->artisan('hisabi:accounts:read-balances', ['account' => $dib->id])->expectsOutput('Added 1 balance check from stored SMS on DIB Current.')->assertSuccessful();
        $this->assertSame([5120.0], BalanceCheck::query()->pluck('balance')->all());

        $this->artisan('hisabi:accounts:read-balances')->expectsOutput('Added 2 balance checks from stored SMS.')->assertSuccessful();
        $this->assertSame([5120.0, 3210.4, 3198.4], BalanceCheck::query()->orderBy('id')->pluck('balance')->all());

        $this->artisan('hisabi:accounts:read-balances')->expectsOutput('Added 0 balance checks from stored SMS.')->assertSuccessful();
        $this->assertSame($before, $this->transactions());

        $this->artisan('hisabi:accounts:read-balances', ['account' => 999])->assertFailed();
    }

    public function test_a_check_another_request_added_first_is_left_alone(): void
    {
        $everyday = Account::factory()->create(['numbers' => ['4821']]);
        $sms = $this->storedBeforeBalances($everyday, 'Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.', 47.35, '2026-12-18 10:15:00');
        // Already there (the same SMS read by another request a moment before): the unique sms_id keeps it to one
        BalanceCheck::create(['account_id' => $everyday->id, 'at' => '2026-12-18 10:15:00', 'transaction_id' => $sms->transaction_id, 'balance' => 3210.4, 'source' => BalanceCheck::SMS, 'sms_id' => $sms->id]);

        $this->assertFalse(app(BalanceReader::class)->fromSms($sms->fresh()));
        $this->assertSame(1, BalanceCheck::count());
    }

    public function test_reading_stored_sms_takes_a_query_per_chunk_not_per_message(): void
    {
        $everyday = Account::factory()->create(['numbers' => ['4821']]);
        foreach (range(1, 30) as $i) {
            $this->storedBeforeBalances($everyday, "Purchase of AED {$i}.00 with Debit Card ending 4821 at SAMPLE SHOP, DUBAI. Avl Balance is AED " . (5000 - $i) . '.00.', $i, '2026-12-18 10:' . sprintf('%02d', $i) . ':00');
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $added = app(BalanceReader::class)->readStored();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(30, $added);
        // The accounts, a chunk, the inserts of that chunk, and the next (empty) chunk
        $this->assertLessThanOrEqual(4, $queries);
    }

    /**
     * A transaction and its stored SMS as they were before balances were read from SMS: no check.
     */
    private function storedBeforeBalances(?Account $account, string $body, float $amount, string $at): Sms
    {
        $transaction = Transaction::factory()->create([
            'amount' => $amount,
            'brand_id' => Brand::factory()->create()->id,
            'account_id' => $account?->id,
            'direction' => Transaction::OUT,
            'created_at' => $at,
        ]);

        return Sms::create(['body' => $body, 'meta' => ['body' => '', 'data' => []], 'transaction_id' => $transaction->id]);
    }

    private function transactions(): array
    {
        return DB::table('transactions')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }
}
