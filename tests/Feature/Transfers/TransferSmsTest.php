<?php

namespace Tests\Feature\Transfers;

use App\Contracts\SmsTransactionProcessor;
use App\Domains\Account\Models\Account;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Transfers read from bank SMS: the templates marked 'transfer' make legs, {to} names the other side, and a leg is
 * linked to the one waiting leg that fits. Made-up numbers, amounts and senders.
 */
class TransferSmsTest extends TestCase
{
    use RefreshDatabase;

    // DIB moving money out to another of the owner's accounts; "731XXXX" shows only the number's first digits
    private const OWN_ACCOUNT_OUT = 'AED 2,000.00 has been drawn from A/C No. 002-100-731XXXX-02 as OWN ACCOUNT TRNSFER. Available balance is  9,000.00';

    // FAB money in, which never says where it came from
    private const FAB_IN = 'An amount of AED 2,000.00 has been credited to your FAB account XXXX6612 on 02/05/2026 .Your balance is AED 12,000.00';

    // Paying a credit card from NBD's app
    private const CARD_PAYMENT = 'CREDIT CARD PAYMENT for 4xxxxxxxxxxx5521 via MOBAPP of AED 1,200.00 was debited from 03/05/2026 09:15.';

    private Account $dib;
    private Account $fab;
    private Account $card;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-05-10 12:00:00');

        $this->dib = Account::factory()->create(['name' => 'DIB Current', 'numbers' => ['7315']]);
        $this->fab = Account::factory()->create(['name' => 'FAB Savings', 'kind' => Account::SAVINGS, 'numbers' => ['6612']]);
        $this->card = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD, 'numbers' => ['5521']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_own_account_money_out_is_a_leg_waiting_for_its_other_side(): void
    {
        $leg = $this->read(self::OWN_ACCOUNT_OUT, '2026-05-01 10:00:00');

        $this->assertSame(Transaction::TRANSFER, $leg->kind);
        $this->assertNull($leg->brand_id);
        $this->assertSame(Transaction::OUT, $leg->direction);
        $this->assertSame(2000.0, $leg->amount);
        $this->assertSame($this->dib->id, $leg->account_id);
        $this->assertSame(0, Transfer::count());
        $this->assertSame(0, Brand::count());
    }

    public function test_a_fab_credit_is_a_leg_coming_in_on_its_account(): void
    {
        $leg = $this->read(self::FAB_IN, '2026-05-02 08:00:00');

        $this->assertSame(Transaction::TRANSFER, $leg->kind);
        $this->assertSame(Transaction::IN, $leg->direction);
        $this->assertSame(2000.0, $leg->amount);
        $this->assertSame($this->fab->id, $leg->account_id);
    }

    public function test_money_out_then_its_money_in_within_four_days_are_linked(): void
    {
        $out = $this->read(self::OWN_ACCOUNT_OUT, '2026-05-01 10:00:00');
        $in = $this->read(self::FAB_IN, '2026-05-02 08:00:00');

        $transfer = Transfer::sole();
        $this->assertSame([$out->id, $in->id], [$transfer->out_transaction_id, $transfer->in_transaction_id]);
    }

    public function test_money_in_then_its_money_out_are_linked_too(): void
    {
        $in = $this->read(self::FAB_IN, '2026-05-02 08:00:00');
        $out = $this->read(self::OWN_ACCOUNT_OUT, '2026-05-01 10:00:00');

        $transfer = Transfer::sole();
        $this->assertSame([$out->id, $in->id], [$transfer->out_transaction_id, $transfer->in_transaction_id]);
    }

    public function test_the_same_day_links_whatever_the_times(): void
    {
        // An SMS without a time sits at midnight, before the out timed later that day
        $out = $this->read(self::OWN_ACCOUNT_OUT, '2026-05-01 18:00:00');
        $in = $this->read(self::FAB_IN, '2026-05-01 00:00:00');

        $this->assertSame([$out->id, $in->id], [Transfer::sole()->out_transaction_id, Transfer::sole()->in_transaction_id]);
    }

    public function test_money_in_more_than_four_days_after_stays_waiting(): void
    {
        $this->read(self::OWN_ACCOUNT_OUT, '2026-05-01 10:00:00');
        $this->read(self::FAB_IN, '2026-05-06 08:00:00');

        $this->assertSame(0, Transfer::count());
    }

    public function test_money_in_before_the_money_out_stays_waiting(): void
    {
        $this->read(self::FAB_IN, '2026-04-30 08:00:00');
        $this->read(self::OWN_ACCOUNT_OUT, '2026-05-01 10:00:00');

        $this->assertSame(0, Transfer::count());
    }

    public function test_two_legs_that_could_be_its_other_side_leave_it_waiting(): void
    {
        $other = Account::factory()->create(['name' => 'Second savings', 'kind' => Account::SAVINGS, 'numbers' => ['8840']]);

        $this->read(self::FAB_IN, '2026-05-02 08:00:00');
        $this->read('An amount of AED 2,000.00 has been credited to your FAB account XXXX8840 on 02/05/2026 .Your balance is AED 5,000.00', '2026-05-02 08:05:00');
        $out = $this->read(self::OWN_ACCOUNT_OUT, '2026-05-01 10:00:00');

        $this->assertSame(0, Transfer::count());
        $this->assertSame([$this->fab->id, $other->id, $this->dib->id], Transaction::query()->where('kind', Transaction::TRANSFER)->orderBy('id')->pluck('account_id')->all());
        $this->assertSame(Transaction::OUT, $out->direction);
    }

    public function test_a_different_amount_or_the_same_account_is_never_its_other_side(): void
    {
        $this->read(self::OWN_ACCOUNT_OUT, '2026-05-01 10:00:00');
        $this->read('An amount of AED 1,999.00 has been credited to your FAB account XXXX6612 on 02/05/2026 .Your balance is AED 11,999.00', '2026-05-02 08:00:00');

        $this->assertSame(0, Transfer::count());
    }

    public function test_a_card_payment_makes_both_legs_linked(): void
    {
        $out = $this->read(self::CARD_PAYMENT);

        $transfer = Transfer::sole();
        $in = Transaction::query()->findOrFail($transfer->in_transaction_id);

        $this->assertSame($out->id, $transfer->out_transaction_id);
        $this->assertSame(Transaction::OUT, $out->direction);
        $this->assertSame(1200.0, $out->amount);
        // The bank's own date, as for any SMS
        $this->assertSame('2026-05-03', $out->created_at->format('Y-m-d'));

        $this->assertSame(Transaction::TRANSFER, $in->kind);
        $this->assertSame(Transaction::IN, $in->direction);
        $this->assertSame($this->card->id, $in->account_id);
        $this->assertSame(1200.0, $in->amount);
        $this->assertTrue($in->created_at->equalTo($out->created_at));

        // The SMS points at the leg it describes
        $this->assertSame($out->id, Sms::sole()->transaction_id);
        $this->assertSame(0, Brand::count());
    }

    public function test_a_card_payment_lands_on_the_account_its_sender_always_uses(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('mac', ['sms:sync'])->plainTextToken;
        $nbd = Account::factory()->create(['name' => 'NBD Current', 'numbers' => ['4821']]);

        $this->withToken($token)->postJson('/api/v1/sms/sync', ['messages' => [
            ['guid' => 'g-1', 'sender' => 'NBD', 'received_at' => '2026-05-02T10:00:00+04:00', 'text' => 'Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.'],
            ['guid' => 'g-2', 'sender' => 'NBD', 'received_at' => '2026-05-03T09:15:00+04:00', 'text' => self::CARD_PAYMENT],
        ]])->assertOk();

        $transfer = Transfer::sole();
        $this->assertSame($nbd->id, Transaction::query()->findOrFail($transfer->out_transaction_id)->account_id);
        $this->assertSame($this->card->id, Transaction::query()->findOrFail($transfer->in_transaction_id)->account_id);
    }

    public function test_a_card_payment_links_the_leg_already_waiting_on_the_card(): void
    {
        $waiting = Transaction::query()->create([
            'amount' => 1200,
            'account_id' => $this->card->id,
            'direction' => Transaction::IN,
            'kind' => Transaction::TRANSFER,
            'created_at' => '2026-05-03 11:00:00',
        ]);

        $out = $this->read(self::CARD_PAYMENT);

        $this->assertSame([$out->id, $waiting->id], [Transfer::sole()->out_transaction_id, Transfer::sole()->in_transaction_id]);
        $this->assertSame(2, Transaction::count());
    }

    public function test_without_an_open_account_a_transfer_message_makes_nothing_as_before(): void
    {
        Account::query()->update(['closed_on' => '2026-04-01']);

        foreach ([self::OWN_ACCOUNT_OUT, self::FAB_IN, self::CARD_PAYMENT] as $message) {
            app(SmsTransactionProcessor::class)->process($message);
        }

        $this->assertSame(0, Transaction::count());
        $this->assertSame(3, Sms::query()->whereNotNull('meta->body')->count());
    }

    public function test_a_leg_never_counts_as_spending_or_income(): void
    {
        $groceries = Category::factory()->create(['type' => Category::EXPENSES]);
        Brand::factory()->create(['category_id' => $groceries->id]);

        $this->read(self::OWN_ACCOUNT_OUT, '2026-05-01 10:00:00');
        $this->read(self::FAB_IN, '2026-05-02 08:00:00');

        $this->actingAs(User::factory()->create())
            ->getJson('/api/v1/home')
            ->assertOk()
            ->assertJsonPath('data.month.spent', 0)
            ->assertJsonPath('data.needs_you.no_brand', 0);
    }

    private function read(string $message, ?string $receivedAt = null): Transaction
    {
        $sms = app(SmsTransactionProcessor::class)->processMessage($message, $receivedAt);

        $this->assertNotNull($sms->transaction_id, "No transaction from: {$message}");

        return Transaction::query()->findOrFail($sms->transaction_id);
    }
}
