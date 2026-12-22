<?php

namespace Tests\Feature\Accounts;

use App\Contracts\SmsTransactionProcessor;
use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Account\Services\AccountService;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A balance check read from an SMS goes where its transaction goes: moved to another account with it (its balance
 * read again for that account), removed with no account, and read when a transaction is put on an account. Banks'
 * real formats, with made-up merchants, numbers and balances.
 */
class SmsChecksFollowTest extends TestCase
{
    use RefreshDatabase;

    private const DEBIT = 'Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.';
    private const CARD = "Credit Card Purchase\nCard Ending: 3307\nAt: Example Store, Dubai\nAmount: AED 61.85\nDate: 08/04/2026, 14:05\nAvailable Limit: AED 9,935.80";

    private Account $everyday;
    private Account $travel;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 18:00:00');

        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT, 'numbers' => ['4821']]);
        $this->travel = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD, 'credit_limit' => 20000]);
        $this->actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_editing_a_purchase_onto_another_current_account_moves_its_check_with_it(): void
    {
        $transaction = $this->fromSms(self::DEBIT);
        $check = BalanceCheck::sole();
        $check->update(['accepted_at' => now()]);
        $joint = Account::factory()->create(['name' => 'Joint', 'kind' => Account::CURRENT]);

        $this->edit($transaction, $joint->id)->assertOk();

        $check->refresh();
        $this->assertSame([$joint->id, 3210.4, $transaction->id], [$check->account_id, $check->balance, $check->transaction_id]);
        // "It's right" was said about Everyday's gap
        $this->assertNull($check->accepted_at);
        $this->assertSame(3210.4, app(AccountService::class)->find($joint->id)->shown());
    }

    public function test_a_cards_check_is_read_again_with_the_new_cards_limit(): void
    {
        $cashback = Account::factory()->create(['name' => 'Cashback card', 'kind' => Account::CREDIT_CARD, 'numbers' => ['3307'], 'credit_limit' => 10000]);
        $transaction = $this->fromSms(self::CARD);
        $this->assertSame([$cashback->id, 64.2], [BalanceCheck::sole()->account_id, BalanceCheck::sole()->balance]);

        $this->edit($transaction, $this->travel->id)->assertOk();

        // 20,000 less the 9,935.80 available
        $this->assertSame([$this->travel->id, 10064.2], [BalanceCheck::sole()->account_id, BalanceCheck::sole()->balance]);
        // B6: the limit it was read against is the new account's, not the old one's
        $this->assertSame(['available' => 9935.8, 'limit' => 20000], BalanceCheck::sole()->meta);

        // A card without a limit can't take it
        $noLimit = Account::factory()->create(['name' => 'Store card', 'kind' => Account::CREDIT_CARD]);
        $this->edit($transaction, $noLimit->id)->assertOk();
        $this->assertSame(0, BalanceCheck::count());
    }

    public function test_moving_a_debit_purchase_from_everyday_to_a_card_takes_its_check_off_everyday(): void
    {
        $transaction = $this->fromSms(self::DEBIT);
        $this->assertSame($this->everyday->id, BalanceCheck::sole()->account_id);

        $this->putOn([$transaction->id], $this->travel->id)->assertOk();

        // The debit card's available balance isn't what a card owes: it's dropped, never set as the card's balance
        $this->assertSame(0, BalanceCheck::count());
        $this->assertSame(47.35, app(AccountService::class)->find($this->travel->id)->shown());
        $this->assertSame(0.0, app(AccountService::class)->find($this->everyday->id)->shown());
    }

    public function test_moving_a_transaction_to_no_account_removes_its_check(): void
    {
        $transaction = $this->fromSms(self::DEBIT);

        $this->putOn([$transaction->id], null)->assertOk();

        $this->assertSame(0, BalanceCheck::count());
        $this->assertNull($transaction->fresh()->account_id);

        // And editing it to none does too
        $other = $this->fromSms('Purchase of AED 12.00 with Debit Card ending 4821 at SUNRISE FLORIST, DUBAI. Avl Balance is AED 3,198.40.');
        $this->assertSame(1, BalanceCheck::count());
        $this->edit($other, null)->assertOk();
        $this->assertSame(0, BalanceCheck::count());
    }

    public function test_move_to_account_from_no_account_reads_the_balance_its_sms_carries(): void
    {
        $transaction = $this->fromSms('Purchase of AED 47.35 with Debit Card ending 7777 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.');
        $this->assertNull($transaction->account_id);
        $this->assertSame(0, BalanceCheck::count());

        $this->putOn([$transaction->id], $this->everyday->id)->assertOk();

        $check = BalanceCheck::sole();
        $this->assertSame([$this->everyday->id, $transaction->id, 3210.4, BalanceCheck::SMS], [$check->account_id, $check->transaction_id, $check->balance, $check->source]);
    }

    public function test_editing_a_transaction_from_no_account_onto_one_reads_its_balance(): void
    {
        $transaction = $this->fromSms('Purchase of AED 47.35 with Debit Card ending 7777 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.');

        $this->edit($transaction, $this->everyday->id)->assertOk();

        $this->assertSame([$this->everyday->id, 3210.4], [BalanceCheck::sole()->account_id, BalanceCheck::sole()->balance]);
    }

    public function test_an_edit_that_keeps_the_account_leaves_the_check_alone(): void
    {
        $transaction = $this->fromSms(self::DEBIT);
        $check = BalanceCheck::sole();
        $check->update(['accepted_at' => now()]);
        $before = DB::table('balance_checks')->get()->all();

        $this->edit($transaction, $this->everyday->id, ['note' => 'Bread'])->assertOk();
        $this->putOn([$transaction->id], $this->everyday->id)->assertOk();

        $this->assertEquals($before, DB::table('balance_checks')->get()->all());
    }

    public function test_a_transfer_edit_takes_the_check_of_a_leg_read_from_an_sms_to_its_new_account(): void
    {
        $fab = Account::factory()->create(['name' => 'FAB Savings', 'kind' => Account::SAVINGS, 'numbers' => ['1234']]);
        $rainy = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS]);
        $leg = $this->fromSms('An amount of AED 6.40 has been credited to your FAB account XXXX1234 on 30/04/2026 .Your balance is AED 10,006.40');
        $this->assertSame($fab->id, BalanceCheck::sole()->account_id);
        $transfer = app(\App\Domains\Transfer\Services\TransferService::class)->settle($leg->id, accountId: $this->everyday->id)->first()->linkedTransfer();

        $this->putJson("/api/v1/transfers/{$transfer->id}", [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => $rainy->id,
            'amount' => 6.4,
            'created_at' => '2026-04-30',
        ])->assertOk();

        $this->assertSame($rainy->id, $leg->fresh()->account_id);
        $this->assertSame([$rainy->id, 10006.4], [BalanceCheck::sole()->account_id, BalanceCheck::sole()->balance]);
        $this->assertSame(1, Transfer::count());
    }

    public function test_moving_many_takes_the_same_queries_as_moving_a_few(): void
    {
        $joint = Account::factory()->create(['name' => 'Joint', 'kind' => Account::CURRENT]);
        $queries = function (int $count) use ($joint): int {
            $ids = [];
            foreach (range(1, $count) as $i) {
                $ids[] = $this->fromSms("Purchase of AED {$i}.00 with Debit Card ending 4821 at SHOP {$count}{$i}, DUBAI. Avl Balance is AED " . (5000 - $i) . '.00.')->id;
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->putOn($ids, $joint->id)->assertOk();
            $made = count(DB::getQueryLog());
            DB::disableQueryLog();

            $this->assertSame($count, BalanceCheck::query()->where('account_id', $joint->id)->whereIn('transaction_id', $ids)->count());

            return $made;
        };

        $this->assertSame($queries(3), $queries(30));
    }

    private function fromSms(string $message): Transaction
    {
        $sms = app(SmsTransactionProcessor::class)->process($message, '2026-12-18 10:15:00')->sole();
        $this->assertNotNull($sms->transaction_id, "No transaction was read from: {$message}");

        return Transaction::query()->findOrFail($sms->transaction_id);
    }

    private function edit(Transaction $transaction, ?int $accountId, array $changes = [])
    {
        return $this->putJson("/api/v1/transactions/{$transaction->id}", [
            'amount' => abs($transaction->amount),
            'brand_id' => $transaction->brand_id,
            'created_at' => $transaction->created_at->format('Y-m-d'),
            'account_id' => $accountId,
            ...$changes,
        ]);
    }

    private function putOn(array $ids, ?int $accountId)
    {
        return $this->putJson('/api/v1/transactions/account', ['ids' => $ids, 'account_id' => $accountId]);
    }
}
