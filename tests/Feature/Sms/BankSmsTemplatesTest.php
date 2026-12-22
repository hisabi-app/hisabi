<?php

namespace Tests\Feature\Sms;

use App\Contracts\SmsTransactionProcessor;
use App\Domains\Account\Models\Account;
use App\Domains\Brand\Models\Brand;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The bank formats in config/hisabi.php, with made-up merchants, amounts and card numbers.
 */
class BankSmsTemplatesTest extends TestCase
{
    use RefreshDatabase;

    // Emirates NBD shows an account number as its first three digits, then two, then two ("101XXX12XXX01")
    private const NBD_INSTANT_TRANSFER_IN = 'Dear Customer, AED 12,500.00 has been credited to your account 101XXX12XXX01 towards instant transfer. The available balance is AED 1,234.56.';
    private const NBD_ACCOUNT_CREDIT = 'AED 9,876.54 has been credited to account 101XXX12XXX01. Current balance is AED 12,345.67. Credits post cut-offs will be available next day.';
    private const NBD_TRANSFERRED_IN = 'AED 500.00 has been transferred to your account 101XXX12XXX01. The available balance is AED 2,345.67.';
    // Note the bank's double space before the number
    private const NBD_TELEGRAPHIC_TRANSFER = 'AED 700.00 has been deducted from your account  101XXX12XXX01 for issuance of Telegraphic Transfer. The available balance is AED 3,456.78.';
    private const NBD_DIRECT_DEBIT = 'AED 2,310.00 has been debited from your account no. 101XXX12XXX01 DDR-1234XXX56XXX-78. The available balance is AED 4,567.89.';
    private const NBD_CASH_WITHDRAWAL = 'Cash Withdrawal of AED 200.00 with Debit Card ending 1234 at Some Grocery Genera, DUBAI. Avl Bal is AED 5,678.90.';
    private const EI_REFUND = 'Dear Customer, Amount of AED 63.40 from Amazon Retail has been credited to your card ending 1234. Available Limit is AED 9,412.35.';
    private const DIB_INWARD = 'AED 1,250.00 has been credited to your a/c 002-100-4567XXX-02 as INWARD UAE FUNDS TRANSFER IPI. Available balance is  21,904.18';

    public function test_nbd_debit_card_purchase()
    {
        $transaction = $this->transactionFrom('Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.');

        $this->assertEquals('CORNER BAKERY LL', $transaction->brand->name);
        $this->assertEquals(47.35, $transaction->amount);
    }

    public function test_nbd_funds_transfer_with_debit_card()
    {
        $transaction = $this->transactionFrom('Funds Transfer of AED 2,340.00 has been made using your Debit Card ending 4821 at SAMPLE EXCHANGE. Your current balance is AED 880.15.');

        $this->assertEquals('SAMPLE EXCHANGE', $transaction->brand->name);
        $this->assertEquals(2340, $transaction->amount);
    }

    public function test_adcb_credit_card_in_aed()
    {
        $transaction = $this->transactionFrom('Credit Card XX9076 was used for AED310.00 on 12/03/2026 18:42:05 at Sunrise Telecom (S, 800111-AE. Available limit  AED8400.00');

        $this->assertEquals('Sunrise Telecom (S', $transaction->brand->name);
        $this->assertEquals(310, $transaction->amount);
        $this->assertEquals('2026-03-12', $transaction->created_at->format('Y-m-d'));
    }

    public function test_adcb_credit_card_in_aed_with_foreign_transaction_fee()
    {
        $transaction = $this->transactionFrom('Credit Card XXX9076 used for AED18.49 (+2.99% foreign txn fee) on 21/03/2026 07:15:33 at STREAMBOX*PREMIUM,SAN JOSE-US. Avl. Cr.limit AED8381.51');

        $this->assertEquals('STREAMBOX*PREMIUM', $transaction->brand->name);
        $this->assertEquals(18.49, $transaction->amount);
        $this->assertEquals('2026-03-21', $transaction->created_at->format('Y-m-d'));
    }

    public function test_emirates_islamic_credit_card_purchase_spanning_several_lines()
    {
        $sms = "Credit Card Purchase\nCard Ending: 3307\nAt: Example Store, Dubai\nAmount: AED 61.85\nDate: 08/04/2026, 14:05\nAvailable Limit: AED 9,935.80";

        $transaction = $this->transactionFrom($sms);

        $this->assertEquals('Example Store', $transaction->brand->name);
        $this->assertEquals(61.85, $transaction->amount);
        $this->assertEquals('2026-04-08', $transaction->created_at->format('Y-m-d'));
        $this->assertEquals($sms, Sms::sole()->body);
    }

    public function test_dib_online_purchase()
    {
        $transaction = $this->transactionFrom('Online Purchase of AED 245.30 from a/c no. 002-100-4567***-02 on 16-APR-2026 09:12 from Example Pay, 800 12345. Available balance is AED 5,120.00');

        $this->assertEquals('Example Pay', $transaction->brand->name);
        $this->assertEquals(245.3, $transaction->amount);
        $this->assertEquals('2026-04-16', $transaction->created_at->format('Y-m-d'));
    }

    public function test_dib_salary_uses_the_existing_salary_brand()
    {
        $salary = Brand::factory()->create(['name' => 'Salary']);

        $transaction = $this->transactionFrom('Salary amount of AED  18,750.00 credited to your A/C no. 002-100-4567***-02 on 25-APR-2026. Available balance is  23,870.00');

        $this->assertTrue($transaction->brand->is($salary));
        $this->assertEquals(18750, $transaction->amount);
        $this->assertEquals('2026-04-25', $transaction->created_at->format('Y-m-d'));
        $this->assertEquals(1, Brand::count());
    }

    public function test_dib_finance_repayment()
    {
        $transaction = $this->transactionFrom('AED 3,200.00 has been drawn from A/C No. 002-100-456XXXX-02 as Finance Repayment. Available balance is  20,670.00');

        $this->assertEquals('Finance Repayment', $transaction->brand->name);
        $this->assertEquals(3200, $transaction->amount);
    }

    public function test_messages_that_are_not_spending_or_income_create_no_transaction()
    {
        $messages = [
            'foreign currency on a credit card' => 'Credit Card XX9076 was used for USD17.40 on 12/03/2026 10:00:00 at SAMPLE HOSTING, +14155550100-US. Available limit  AED8000.00',
            'foreign currency on a debit card' => 'Purchase of USD 3.65 with Debit Card ending 4821 at CLOUD SERVICES, seattle.example. Avl Balance is AED 3,000.00.  Pls refer stmt for exact amt.',
            'foreign currency on a multi-line message' => "Credit Card Purchase\nCard Ending: 3307\nAt: Example Hosting, Dublin\nAmount: USD 14.70\nDate: 08/04/2026, 14:05\nAvailable Limit: AED 9,890.00",
            'reversal' => 'An amount of USD6.35 has been reversed to your Credit Card XXX9076 on 12/03/2026 10:00:00 by SAMPLE INC.,+14155550100-US.',
            'card payment' => 'Your payment of AED 850 against Credit Card no. XXX9076 was received at 10:15 AM on 12/03/2026. Thank you.',
            'card payment confirmation' => 'This is to confirm receipt of your payment of AED 430.00 towards your Credit Card starting with 123456  on 12/03/2026. Available limit is   AED 9,500.00.',
            'FAB remittance' => "Inward Remittance \nAccount XXXX1234 \nDate 30/04/2026 \nCredit  \nAED 430.00\nBalance AED 10,430.00",
            'declined' => 'Transaction of AED 120.00 on your Card 4821 at shop.example.com was declined due to insufficient limit. For details call 600000000',
            'billing alert' => 'Cr.Card XXX9076 Billing alert: Pay AED1200.00 to avoid fin.charges; Tot. billed: AED4760.00; Pay min. AED250.00 by Nov 25 2026 to avoid AED83.40 late fees.',
            'statement reminder' => "Reminder for Credit Card Payment\nCard Starting: 123456\nDue Date: 25/04/2026\nMinimum Amount Due: AED 250.00\nAmount to be paid to avoid charges: AED 1,200.00\nPlease pay on or before due date to avoid commitment to donate amount.",
            'OTP' => 'Dear Customer, to complete adding your card ending 4821 to the digital wallet, retrieve the OTP from the app. Do not share your OTP !',
        ];

        foreach ($messages as $kind => $sms) {
            app(SmsTransactionProcessor::class)->process($sms);

            $this->assertEquals(0, Transaction::count(), "A {$kind} message created a transaction");
        }
    }

    public function test_dib_own_account_transfer_is_money_out_waiting_for_its_other_side()
    {
        $dib = Account::factory()->create(['numbers' => ['4567']]);

        $leg = $this->transactionFrom('AED 1,850.00 has been drawn from A/C No. 002-100-456XXXX-02 as OWN ACCOUNT TRNSFER. Available balance is  18,670.00');

        $this->assertSame(Transaction::TRANSFER, $leg->kind);
        $this->assertSame(Transaction::OUT, $leg->direction);
        $this->assertNull($leg->brand_id);
        $this->assertEquals(1850, $leg->amount);
        $this->assertSame($dib->id, $leg->account_id);
        $this->assertEquals(0, Brand::count());
    }

    public function test_fab_account_credit_is_money_in_on_its_account()
    {
        $fab = Account::factory()->create(['numbers' => ['1234']]);

        $leg = $this->transactionFrom('An amount of AED 6.40 has been credited to your FAB account XXXX1234 on 30/04/2026 .Your balance is AED 10,006.40');

        $this->assertSame(Transaction::TRANSFER, $leg->kind);
        $this->assertSame(Transaction::IN, $leg->direction);
        $this->assertEquals(6.4, $leg->amount);
        $this->assertSame($fab->id, $leg->account_id);
        $this->assertEquals(0, Brand::count());
    }

    public function test_fab_account_credit_without_a_number_is_still_money_in()
    {
        Account::factory()->create(['numbers' => ['1234']]);

        $leg = $this->transactionFrom('An amount of AED 75.00 has been credited to your FAB account. Your balance is AED 10,075.00');

        $this->assertSame(Transaction::TRANSFER, $leg->kind);
        $this->assertSame(Transaction::IN, $leg->direction);
        $this->assertNull($leg->account_id);
    }

    public function test_nbd_credit_card_payment_is_a_transfer_into_the_card()
    {
        $card = Account::factory()->create(['kind' => Account::CREDIT_CARD, 'numbers' => ['3390']]);

        $out = $this->transactionFrom('CREDIT CARD PAYMENT for 5xxxxxxxxxxx3390 via MOBAPP of AED 640.00 was debited from 11/03/2026 08:30.');

        $this->assertSame(Transaction::TRANSFER, $out->kind);
        $this->assertSame(Transaction::OUT, $out->direction);
        $this->assertEquals(640, $out->amount);
        $this->assertEquals('2026-03-11', $out->created_at->format('Y-m-d'));
        $this->assertSame($card->id, Transfer::sole()->inTransaction->account_id);
        $this->assertEquals(0, Brand::count());
    }

    public function test_mobapp_bill_payment_that_is_not_a_card_payment_is_still_spending_at_its_brand()
    {
        // Regression: only "CREDIT CARD PAYMENT for ... via MOBAPP" is a transfer; any other biller name there
        // (a utility, a loan, etc.) must still fall through to the standard {brand} PAYMENT template.
        Account::factory()->create(['numbers' => ['123456']]);

        $transaction = $this->transactionFrom('UTILITY BILL PAYMENT for 2000123456 via MOBAPP of AED 450.00 was debited from 05/03/2026 10:00.');

        $this->assertSame(Transaction::STANDARD, $transaction->kind);
        $this->assertSame(Transaction::OUT, $transaction->direction);
        $this->assertEquals('UTILITY BILL', $transaction->brand->name);
        $this->assertEquals(450, $transaction->amount);
        $this->assertEquals('2026-03-05', $transaction->created_at->format('Y-m-d'));
    }

    public function test_without_an_open_account_moves_between_accounts_create_no_transaction()
    {
        $messages = [
            'own account transfer out' => 'AED 1,850.00 has been drawn from A/C No. 002-100-456XXXX-02 as OWN ACCOUNT TRNSFER. Available balance is  18,670.00',
            'FAB account credit' => 'An amount of AED 6.40 has been credited to your FAB account XXXX1234 on 30/04/2026 .Your balance is AED 10,006.40',
            'card payment' => 'CREDIT CARD PAYMENT for 5xxxxxxxxxxx3390 via MOBAPP of AED 640.00 was debited from 11/03/2026 08:30.',
            'NBD instant transfer in' => self::NBD_INSTANT_TRANSFER_IN,
            'NBD account credit' => self::NBD_ACCOUNT_CREDIT,
            'NBD transfer to your account' => self::NBD_TRANSFERRED_IN,
            'NBD telegraphic transfer' => self::NBD_TELEGRAPHIC_TRANSFER,
            'DIB inward transfer' => self::DIB_INWARD,
        ];

        foreach ($messages as $kind => $sms) {
            app(SmsTransactionProcessor::class)->process($sms);

            $this->assertEquals(0, Transaction::count(), "A {$kind} message created a transaction");
        }

        // Still recognised, so none of them waits in "SMS not read"
        $this->assertEquals(0, Sms::query()->where('meta', '[]')->count());
    }

    public function test_nbd_instant_transfer_credit_is_money_in_on_its_account()
    {
        $nbd = Account::factory()->create(['numbers' => ['101']]);

        $leg = $this->transactionFrom(self::NBD_INSTANT_TRANSFER_IN);

        $this->assertSame(Transaction::TRANSFER, $leg->kind);
        $this->assertSame(Transaction::IN, $leg->direction);
        $this->assertNull($leg->brand_id);
        $this->assertEquals(12500, $leg->amount);
        $this->assertSame($nbd->id, $leg->account_id);
        $this->assertEquals(0, Brand::count());
    }

    public function test_nbd_account_credit_is_money_in_on_its_account()
    {
        $nbd = Account::factory()->create(['numbers' => ['101']]);

        $leg = $this->transactionFrom(self::NBD_ACCOUNT_CREDIT);

        $this->assertSame(Transaction::TRANSFER, $leg->kind);
        $this->assertSame(Transaction::IN, $leg->direction);
        $this->assertEquals(9876.54, $leg->amount);
        $this->assertSame($nbd->id, $leg->account_id);
    }

    public function test_nbd_transfer_to_your_account_is_money_in_on_it()
    {
        $nbd = Account::factory()->create(['numbers' => ['101']]);

        $leg = $this->transactionFrom(self::NBD_TRANSFERRED_IN);

        $this->assertSame(Transaction::TRANSFER, $leg->kind);
        $this->assertSame(Transaction::IN, $leg->direction);
        $this->assertEquals(500, $leg->amount);
        $this->assertSame($nbd->id, $leg->account_id);
    }

    public function test_nbd_telegraphic_transfer_is_money_out_waiting_for_its_other_side()
    {
        $nbd = Account::factory()->create(['numbers' => ['101']]);

        $leg = $this->transactionFrom(self::NBD_TELEGRAPHIC_TRANSFER);

        $this->assertSame(Transaction::TRANSFER, $leg->kind);
        $this->assertSame(Transaction::OUT, $leg->direction);
        $this->assertNull($leg->brand_id);
        $this->assertEquals(700, $leg->amount);
        $this->assertSame($nbd->id, $leg->account_id);
        $this->assertEquals(0, Transfer::count());
    }

    public function test_nbd_direct_debit_is_a_payment_at_its_mandate_reference()
    {
        $nbd = Account::factory()->create(['numbers' => ['101']]);

        $transaction = $this->transactionFrom(self::NBD_DIRECT_DEBIT);

        $this->assertSame(Transaction::STANDARD, $transaction->kind);
        $this->assertSame(Transaction::OUT, $transaction->direction);
        $this->assertEquals('DDR-1234XXX56XXX-78', $transaction->brand->name);
        $this->assertEquals(2310, $transaction->amount);
        $this->assertSame($nbd->id, $transaction->account_id);
    }

    public function test_nbd_cash_withdrawal_is_a_payment_at_cash_withdrawal_not_at_the_atm()
    {
        $transaction = $this->transactionFrom(self::NBD_CASH_WITHDRAWAL);

        $this->assertSame(Transaction::STANDARD, $transaction->kind);
        $this->assertSame(Transaction::OUT, $transaction->direction);
        $this->assertEquals('Cash Withdrawal', $transaction->brand->name);
        $this->assertEquals(200, $transaction->amount);
        $this->assertEquals('Cash Withdrawal', Sms::sole()->meta['data']['brand']);
    }

    public function test_emirates_islamic_refund_is_money_back_at_its_brand()
    {
        $card = Account::factory()->create(['kind' => Account::CREDIT_CARD, 'numbers' => ['1234'], 'credit_limit' => 15000]);

        $refund = $this->transactionFrom(self::EI_REFUND);

        $this->assertSame(Transaction::STANDARD, $refund->kind);
        $this->assertEquals('Amazon Retail', $refund->brand->name);
        // Stored like a refund typed by hand: negative, so the brand's spending goes down once it has a category
        $this->assertEquals(-63.4, $refund->amount);
        $this->assertTrue($refund->movesIn());
        $this->assertSame($card->id, $refund->account_id);
    }

    public function test_dib_inward_transfer_is_money_in_on_its_account()
    {
        $dib = Account::factory()->create(['numbers' => ['4567']]);

        $leg = $this->transactionFrom(self::DIB_INWARD);

        $this->assertSame(Transaction::TRANSFER, $leg->kind);
        $this->assertSame(Transaction::IN, $leg->direction);
        $this->assertNull($leg->brand_id);
        $this->assertEquals(1250, $leg->amount);
        $this->assertSame($dib->id, $leg->account_id);
    }

    private function transactionFrom(string $sms): Transaction
    {
        app(SmsTransactionProcessor::class)->process($sms);

        $transaction = Sms::sole()->transaction;
        $this->assertNotNull($transaction, "No transaction was created from: {$sms}");

        return $transaction;
    }
}
