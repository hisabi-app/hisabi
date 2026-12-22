<?php

namespace Tests\Feature\Accounts;

use App\Contracts\SmsTransactionProcessor;
use App\Domains\Account\Models\Account;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The bank formats in config/hisabi.php, with made-up merchants, amounts and numbers.
 */
class SmsLandsOnAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_purchase_with_a_known_card_lands_on_its_account_as_money_out(): void
    {
        $everyday = Account::factory()->create(['name' => 'Everyday', 'numbers' => ['1290', '4821']]);

        $transaction = $this->transactionFrom('Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.');

        $this->assertSame($everyday->id, $transaction->account_id);
        $this->assertSame(Transaction::OUT, $transaction->direction);
    }

    public function test_a_credit_template_gives_money_in(): void
    {
        $everyday = Account::factory()->create(['numbers' => ['5501']]);

        $transaction = $this->transactionFrom('Salary of AED 18,000.00 has been credited to your account no. XXX5501 on 25/04/2026 10:00.');

        $this->assertSame('Salary', $transaction->brand->name);
        $this->assertSame($everyday->id, $transaction->account_id);
        $this->assertSame(Transaction::IN, $transaction->direction);
    }

    public function test_every_credit_template_gives_money_in(): void
    {
        $messages = [
            'Salary of AED 70,000.00 has been credited into your account XXX99XXX.',
            'Your Salary of AED 18,000.00 has been credited to your account no. XXX5501 on 25/04/2026 10:00.',
            'Salary amount of AED  18,750.00 credited to your A/C no. 002-100-4567***-02 on 25-APR-2026. Available balance is  23,870.00',
        ];

        foreach ($messages as $message) {
            app(SmsTransactionProcessor::class)->process($message);
        }

        $this->assertSame([Transaction::IN], Transaction::query()->distinct()->pluck('direction')->all());
    }

    public function test_a_card_no_account_has_leaves_the_transaction_without_one(): void
    {
        Account::factory()->create(['numbers' => ['4821']]);

        $transaction = $this->transactionFrom('Credit Card XX9076 was used for AED310.00 on 12/03/2026 18:42:05 at Sunrise Telecom (S, 800111-AE. Available limit  AED8400.00');

        $this->assertNull($transaction->account_id);
        $this->assertSame(Transaction::OUT, $transaction->direction);
    }

    public function test_a_dib_purchase_with_a_masked_account_number_lands_on_its_account(): void
    {
        // DIB's own templates end {account} in a short channel suffix ("-02"); the real number is the run before it
        $account = Account::factory()->create(['numbers' => ['4567']]);

        $transaction = $this->transactionFrom('Online Purchase of AED 245.30 from A/C no. 002-100-4567***-02 on 25-APR-2026 10:00 from SAMPLE STORE,');

        $this->assertSame($account->id, $transaction->account_id);
    }

    public function test_a_dib_message_that_only_shows_the_leading_digits_still_lands_on_its_account(): void
    {
        // Only the first digits are shown before the mask ("456XXXX"): that run is a prefix of the stored number
        $account = Account::factory()->create(['numbers' => ['4567']]);

        $transaction = $this->transactionFrom('AED 500.00 has been drawn from A/C No. 002-100-456XXXX-02 as Finance Repayment. Available balance is  10,000.00');

        $this->assertSame($account->id, $transaction->account_id);
    }

    public function test_a_salary_message_with_no_number_does_not_fall_back_to_an_unrelated_registered_card(): void
    {
        $card = Account::factory()->create(['kind' => Account::CREDIT_CARD, 'numbers' => ['1234']]);
        $token = User::factory()->create()->createToken('mac', ['sms:sync'])->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/sms/sync', ['messages' => [
            $this->message('guid-1', 'Credit Card XX1234 was used for AED150.00 on 01/12/2026 10:00 at SAMPLE BRAND,'),
            // An unregistered debit card from the same sender: it shouldn't count toward the card as the one account
            $this->message('guid-2', 'Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.'),
            $this->message('guid-3', 'Salary of AED 70,000.00 has been credited into your account XXX99XXX.'),
        ]])->assertOk();

        $salary = Sms::query()->where('external_id', 'guid-3')->sole()->transaction;
        $this->assertNull($salary->account_id);
    }

    public function test_a_synced_message_without_a_number_lands_where_the_senders_messages_did(): void
    {
        $current = Account::factory()->create(['numbers' => ['4821']]);
        $token = User::factory()->create()->createToken('mac', ['sms:sync'])->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/sms/sync', ['messages' => [
            $this->message('guid-1', 'Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.'),
            // Says nothing about the account
            $this->message('guid-2', 'Salary of AED 70,000.00 has been credited into your account XXX99XXX.'),
        ]])->assertOk();

        $salary = Sms::query()->where('external_id', 'guid-2')->sole()->transaction;
        $this->assertSame($current->id, $salary->account_id);
        $this->assertSame(Transaction::IN, $salary->direction);
    }

    public function test_a_pasted_message_finds_its_account_too(): void
    {
        $card = Account::factory()->create(['kind' => Account::CREDIT_CARD, 'numbers' => ['3307']]);

        $this->actingAs(User::factory()->create())
            ->postJson('/api/v1/sms', ['body' => "Credit Card Purchase\nCard Ending: 3307\nAt: Example Store, Dubai\nAmount: AED 61.85\nDate: 08/04/2026, 14:05\nAvailable Limit: AED 9,935.80"])
            ->assertSuccessful();

        $this->assertSame($card->id, Transaction::sole()->account_id);
    }

    private function transactionFrom(string $sms): Transaction
    {
        app(SmsTransactionProcessor::class)->process($sms);

        $transaction = Sms::sole()->transaction;
        $this->assertNotNull($transaction, "No transaction was created from: {$sms}");

        return $transaction;
    }

    private function message(string $guid, string $text): array
    {
        return ['guid' => $guid, 'sender' => 'EmiratesNBD', 'received_at' => now()->subHour()->toIso8601String(), 'text' => $text];
    }
}
