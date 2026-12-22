<?php

namespace Tests\Feature\Sms;

use App\Contracts\SmsTransactionProcessor;
use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandService;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Domains\Transfer\Models\Transfer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The bank messages read since accounts: money in from elsewhere waits for its other side (or links to it), a cash
 * withdrawal lands at the owner's cash brand, a direct debit at the brand its mandate was merged into, and a refund
 * lowers what was spent. Made-up numbers, merchants, amounts and senders.
 */
class BankCreditsAndRefundsTest extends TestCase
{
    use RefreshDatabase;

    private const NBD_INSTANT_TRANSFER_IN = 'Dear Customer, AED 12,500.00 has been credited to your account 101XXX12XXX01 towards instant transfer. The available balance is AED 13,734.56.';
    private const DIB_OWN_ACCOUNT_OUT = 'AED 12,500.00 has been drawn from A/C No. 002-100-456XXXX-02 as OWN ACCOUNT TRNSFER. Available balance is  20,670.00';
    private const NBD_CASH_WITHDRAWAL = 'Cash Withdrawal of AED 200.00 with Debit Card ending 4821 at EXAMPLE BANK ATM, DUBAI. Avl Bal is AED 5,678.90.';
    private const NBD_DIRECT_DEBIT = 'AED 2,310.00 has been debited from your account no. 101XXX12XXX01 DDR-1234XXX56XXX-78. The available balance is AED 4,567.89.';
    private const EI_PURCHASE = "Credit Card Purchase\nCard Ending: 3307\nAt: Amazon Retail, Dubai\nAmount: AED 200.00\nDate: 05/12/2026, 14:05\nAvailable Limit: AED 14,800.00";
    private const EI_REFUND = 'Dear Customer, Amount of AED 63.40 from Amazon Retail has been credited to your card ending 3307. Available Limit is AED 14,863.40.';

    private Account $nbd;
    private Account $dib;
    private Account $card;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 12:00:00');

        $this->nbd = Account::factory()->create(['name' => 'NBD Current', 'numbers' => ['101', '4821']]);
        $this->dib = Account::factory()->create(['name' => 'DIB Current', 'numbers' => ['4567']]);
        $this->card = Account::factory()->create(['name' => 'Shopping card', 'kind' => Account::CREDIT_CARD, 'numbers' => ['3307'], 'credit_limit' => 15000]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_an_nbd_credit_waits_for_its_other_side_with_the_balance_it_gives(): void
    {
        $leg = $this->read(self::NBD_INSTANT_TRANSFER_IN, '2026-12-10 09:30:00');

        $this->assertSame(Transaction::TRANSFER, $leg->kind);
        $this->assertSame(Transaction::IN, $leg->direction);
        $this->assertSame(12500.0, $leg->amount);
        $this->assertSame($this->nbd->id, $leg->account_id);
        $this->assertSame(0, Transfer::count());

        $check = BalanceCheck::sole();
        $this->assertSame($this->nbd->id, $check->account_id);
        $this->assertSame($leg->id, $check->transaction_id);
        $this->assertSame(BalanceCheck::SMS, $check->source);
        $this->assertEquals(13734.56, $check->balance);

        // More than four days on, Needs you asks where it came from
        $this->actingAs(User::factory()->create())->getJson('/api/v1/home')
            ->assertJsonPath('data.needs_you.waiting_legs.count', 1)
            ->assertJsonPath('data.needs_you.waiting_legs.items.0.id', $leg->id)
            ->assertJsonPath('data.needs_you.waiting_legs.items.0.transfer.waiting', true)
            ->assertJsonPath('data.needs_you.waiting_legs.items.0.transfer.to.name', 'NBD Current');
    }

    public function test_money_out_of_dib_and_the_nbd_credit_it_made_link_up(): void
    {
        $out = $this->read(self::DIB_OWN_ACCOUNT_OUT, '2026-12-18 10:00:00');
        $in = $this->read(self::NBD_INSTANT_TRANSFER_IN, '2026-12-18 10:02:00');

        $this->assertSame($this->dib->id, $out->account_id);
        $this->assertSame($this->nbd->id, $in->account_id);

        $transfer = Transfer::sole();
        $this->assertSame([$out->id, $in->id], [$transfer->out_transaction_id, $transfer->in_transaction_id]);
    }

    public function test_a_cash_withdrawal_lands_at_the_brand_that_has_cash_withdrawal_as_an_alias(): void
    {
        $cash = Brand::factory()->create(['name' => 'Pocket Money', 'aliases' => ['Cash Withdrawal']]);

        $withdrawal = $this->read(self::NBD_CASH_WITHDRAWAL, '2026-12-19 18:07:00');

        $this->assertTrue($withdrawal->brand->is($cash));
        $this->assertSame(Transaction::STANDARD, $withdrawal->kind);
        $this->assertSame(Transaction::OUT, $withdrawal->direction);
        $this->assertSame(200.0, $withdrawal->amount);
        $this->assertSame($this->nbd->id, $withdrawal->account_id);
        $this->assertSame(1, Brand::count());
        $this->assertEquals(5678.90, BalanceCheck::sole()->balance);
    }

    public function test_a_direct_debit_merged_into_the_loans_brand_lands_there_next_month(): void
    {
        $loan = Brand::factory()->create(['name' => 'Car Loan']);

        $first = $this->read(self::NBD_DIRECT_DEBIT, '2026-11-01 08:00:00');
        app(BrandService::class)->merge($loan->id, [$first->brand_id]);

        $next = $this->read(str_replace('4,567.89', '3,419.89', self::NBD_DIRECT_DEBIT), '2026-12-01 08:00:00');

        $this->assertTrue($next->brand->is($loan));
        $this->assertSame(['DDR-1234XXX56XXX-78'], $loan->fresh()->aliases);
    }

    public function test_an_emirates_islamic_refund_lowers_that_months_spending_at_its_brand(): void
    {
        $shopping = Category::factory()->create(['name' => 'Shopping', 'type' => Category::EXPENSES]);
        $amazon = Brand::factory()->create(['name' => 'Amazon', 'category_id' => $shopping->id]);
        $december = [Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31 23:59:59')];
        $ledger = app(Ledger::class);

        $this->read(self::EI_PURCHASE, '2026-12-05 14:06:00');
        $refund = $this->read(self::EI_REFUND, '2026-12-12 11:20:00');

        $this->assertTrue($refund->brand->is($amazon));
        $this->assertSame(-63.4, $refund->amount);
        $this->assertTrue($refund->movesIn());
        $this->assertSame($this->card->id, $refund->account_id);

        $this->assertEqualsWithDelta(136.60, $ledger->spending($december), 0.001);
        $this->assertEqualsWithDelta(136.60, $ledger->sum($ledger->ofBrand($amazon->id)), 0.001);

        // The card owes less by the full amount, and the limit the bank gives agrees
        $this->card->refresh();
        $this->assertEqualsWithDelta(136.60, $this->card->toShown($ledger->balanceAt($this->card, now())), 0.001);
        $this->assertEquals(136.60, BalanceCheck::query()->where('transaction_id', $refund->id)->value('balance'));
    }

    public function test_a_refund_at_a_brand_without_a_category_lowers_spending_once_it_gets_one(): void
    {
        $refund = $this->read(str_replace('Amazon Retail', 'Sample Outlet', self::EI_REFUND), '2026-12-12 11:20:00');

        $this->assertNull($refund->brand->category_id);
        $this->assertSame(-63.4, $refund->amount);
        $this->assertTrue($refund->movesIn());

        $refund->brand->update(['category_id' => Category::factory()->create(['type' => Category::EXPENSES])->id]);

        $this->assertEqualsWithDelta(-63.4, app(Ledger::class)->spending(), 0.001);
    }

    public function test_an_income_template_still_stores_its_money_as_the_bank_wrote_it(): void
    {
        // Only templates marked as refunds are shaped: a salary credit stays income, as before
        $salary = Brand::factory()->create(['name' => 'Salary', 'category_id' => Category::factory()->create(['type' => Category::INCOME])->id]);

        $credit = $this->read('Salary amount of AED  18,750.00 credited to your A/C no. 002-100-4567***-02 on 25-NOV-2026. Available balance is  23,870.00');

        $this->assertTrue($credit->brand->is($salary));
        $this->assertSame(18750.0, $credit->amount);
        $this->assertSame(Transaction::IN, $credit->direction);
    }

    private function read(string $message, ?string $receivedAt = null): Transaction
    {
        $sms = app(SmsTransactionProcessor::class)->processMessage($message, $receivedAt, ['sender' => 'Bank', 'received_at' => $receivedAt]);

        $this->assertNotNull($sms->transaction_id, "No transaction from: {$message}");

        return Transaction::query()->with('brand')->findOrFail($sms->transaction_id);
    }
}
