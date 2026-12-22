<?php

namespace Tests\Feature\AI\Mcp;

use App\Contracts\SmsTransactionProcessor;
use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\AddTransaction;
use App\Domains\AI\Mcp\Tools\Balance;
use App\Domains\AI\Mcp\Tools\FindTransactions;
use App\Domains\AI\Mcp\Tools\Overview;
use App\Domains\AI\Mcp\Tools\Transactions;
use App\Domains\AI\Mcp\Tools\UndoChange;
use App\Domains\AI\Mcp\Tools\UpdateTransaction;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The transaction tools with accounts: adding and changing a transaction's account and direction, finding and listing
 * them by account, an account's balance, and Needs you's account items in the overview. Every number here is invented.
 */
class TransactionAccountToolsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Brand $shop;
    private Brand $employer;
    private Account $everyday;
    private Account $visa;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->connect('Claude');
        $this->shop = Brand::factory()->create([
            'name' => 'Corner Shop',
            'category_id' => Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES])->id,
        ]);
        $this->employer = Brand::factory()->create([
            'name' => 'Acme Payroll',
            'category_id' => Category::factory()->create(['name' => 'Pay', 'type' => Category::INCOME])->id,
        ]);
        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT, 'numbers' => ['4821']]);
        $this->visa = Account::factory()->create(['name' => 'Visa', 'kind' => Account::CREDIT_CARD]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_adds_a_transaction_on_an_account_by_name_or_id(): void
    {
        HisabiServer::tool(AddTransaction::class, ['amount' => 45, 'brand' => 'Corner Shop', 'date' => '2026-12-03', 'account' => 'everyday'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'transaction.account' => 'Everyday',
                'transaction.direction' => 'out',
                'change.summary' => 'Added 45.00 at Corner Shop on Everyday',
            ]);

        // Income at Corner Shop, an EXPENSES brand, is a refund (B5): stored negative with the brand's own direction, out
        HisabiServer::tool(AddTransaction::class, ['amount' => 20, 'brand' => 'Corner Shop', 'date' => '2026-12-04', 'account' => (string) $this->visa->id, 'direction' => 'in'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.account' => 'Visa', 'transaction.direction' => 'out', 'transaction.amount' => -20]);

        $rows = Transaction::query()->orderBy('id')->get();
        $this->assertSame([$this->everyday->id, $this->visa->id], $rows->pluck('account_id')->all());
        $this->assertSame(['out', 'out'], $rows->pluck('direction')->all());
        $this->assertSame([45.0, -20.0], $rows->pluck('amount')->all());
    }

    public function test_adding_income_at_a_spending_brand_stores_it_as_a_refund(): void
    {
        HisabiServer::tool(AddTransaction::class, ['amount' => 45, 'brand' => 'Corner Shop', 'date' => '2026-12-03', 'direction' => 'in'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.direction' => 'out', 'transaction.amount' => -45]);

        $transaction = Transaction::sole();
        $this->assertSame(-45.0, $transaction->amount);
        $this->assertSame('out', $transaction->direction);
    }

    public function test_adding_with_a_time_counts_after_the_same_days_balance_check(): void
    {
        BalanceCheck::create(['account_id' => $this->everyday->id, 'at' => '2026-12-20 09:30:00', 'balance' => 300, 'source' => BalanceCheck::TYPED]);

        HisabiServer::tool(AddTransaction::class, [
            'amount' => 20, 'brand' => 'Corner Shop', 'date' => '2026-12-20', 'time' => '13:00', 'account' => 'Everyday',
        ])->assertOk();

        HisabiServer::tool(Balance::class, ['account' => 'Everyday'])->assertOk()->assertStructuredContentPaths(['balance' => 280]);
    }

    public function test_adding_refuses_a_closed_or_unknown_account_and_a_wrong_direction(): void
    {
        $this->visa->update(['closed_on' => '2026-11-30']);

        HisabiServer::tool(AddTransaction::class, ['amount' => 45, 'brand' => 'Corner Shop', 'date' => '2026-12-03', 'account' => 'Visa'])
            ->assertHasErrors(['Visa was closed on 2026-11-30; give an open account']);
        HisabiServer::tool(AddTransaction::class, ['amount' => 45, 'brand' => 'Corner Shop', 'date' => '2026-12-03', 'account' => 'Evreyday'])
            ->assertHasErrors(['No account matches "Evreyday". The closest: Everyday']);
        HisabiServer::tool(AddTransaction::class, ['amount' => 45, 'brand' => 'Corner Shop', 'date' => '2026-12-03', 'direction' => 'up'])
            ->assertHasErrors(['The direction is out or in.']);

        $this->assertSame(0, Transaction::count());
    }

    public function test_it_moves_a_transaction_to_an_account_takes_it_off_and_undo_puts_it_back(): void
    {
        $transaction = $this->spend(null, 45, '2026-12-03 10:00:00');
        $before = $this->snapshot();

        $on = HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'account' => 'Visa'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.account' => 'Visa', 'change.summary' => 'Put 45.00 at Corner Shop on Visa']);
        $this->assertSame($this->visa->id, $transaction->fresh()->account_id);

        $off = HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'account' => 'none'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.account' => null, 'change.summary' => 'Took 45.00 at Corner Shop off Visa']);
        $this->assertNull($transaction->fresh()->account_id);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($off, 'change.group')])->assertOk();
        HisabiServer::tool(UndoChange::class, ['group' => $this->value($on, 'change.group')])->assertOk();
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_changing_the_direction_and_a_brand_of_the_other_kind_turns_it(): void
    {
        $transaction = $this->spend($this->everyday, 45, '2026-12-03 10:00:00');

        // Moved to an income brand it matched, direction follows (no direction given, no SMS, not a refund)
        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'brand' => 'Acme Payroll'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.brand' => 'Acme Payroll', 'transaction.direction' => 'in']);
        $this->assertSame('in', $transaction->fresh()->direction);
        $this->assertSame(45.0, $transaction->fresh()->amount);

        // Back on a spending brand, it turns out again
        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'brand' => 'Corner Shop'])->assertOk();
        $this->assertSame('out', $transaction->fresh()->direction);
        $this->assertSame(45.0, $transaction->fresh()->amount);

        // Unless the direction is given: money out at an income brand is the mirror (B5) — stored negative, in,
        // not literally "out" — and only the brand really changed (movesIn() stays "out" either side), so the
        // summary reads as a plain move, not a direction change
        $result = HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'brand' => 'Acme Payroll', 'direction' => 'out'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.direction' => 'in', 'transaction.amount' => -45]);
        $this->assertSame('Moved 45.00 from Corner Shop to Acme Payroll', $this->value($result, 'change.summary'));
        $this->assertSame('in', $transaction->fresh()->direction);
        $this->assertSame(-45.0, $transaction->fresh()->amount);
    }

    public function test_an_sms_backed_direction_is_the_banks_own_fact_and_never_follows_the_brand(): void
    {
        $transaction = Transaction::factory()->create([
            'brand_id' => $this->employer->id,
            'account_id' => $this->everyday->id,
            'direction' => Transaction::IN,
            'amount' => 9000,
            'note' => null,
            'created_at' => '2026-12-01 10:00:00',
        ]);
        Sms::create([
            'body' => 'Salary of AED 9,000.00 has been credited into your account',
            'meta' => ['body' => '{brand} of AED {amount} has been credited into ', 'data' => ['brand' => 'Salary', 'amount' => '9,000.00']],
            'transaction_id' => $transaction->id,
        ]);

        // Moved to a spending brand, the SMS's own credit stays real: B5 re-shapes it onto the new brand instead
        // of flipping it to match (−9,000/out), since a brand, with or without a category, never gets to say an
        // SMS's money moved the other way
        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'brand' => 'Corner Shop'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.brand' => 'Corner Shop', 'transaction.direction' => 'out', 'transaction.amount' => -9000]);

        $fresh = $transaction->fresh();
        $this->assertSame('out', $fresh->direction);
        $this->assertSame(-9000.0, $fresh->amount);
        // The real movement never changed: still a 9,000 credit
        $this->assertTrue($fresh->movesIn());
    }

    public function test_a_hand_made_transaction_moved_to_a_new_uncategorized_brand_keeps_its_direction(): void
    {
        $transaction = Transaction::factory()->create([
            'brand_id' => $this->employer->id,
            'account_id' => $this->everyday->id,
            'direction' => Transaction::IN,
            'amount' => 500,
            'note' => null,
            'created_at' => '2026-12-01 10:00:00',
        ]);

        // "Acme Salary" doesn't exist yet: brandNamed() makes it without a category, which can't say which way the money moved
        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'brand' => 'Acme Salary'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.brand' => 'Acme Salary', 'new_brand' => true, 'transaction.direction' => 'in']);

        $this->assertSame('in', $transaction->fresh()->direction);
        $this->assertNull(Brand::where('name', 'Acme Salary')->sole()->category_id);
    }

    public function test_putting_a_stored_refund_onto_an_account_keeps_it_a_refund(): void
    {
        // B7: update_transaction takes the same path as Edit; writing its given (shown, positive) amount raw while
        // moving a refund off no account turned it into a plain purchase instead of keeping its stored shape
        $refund = Transaction::factory()->create(['brand_id' => $this->shop->id, 'amount' => -45, 'direction' => Transaction::OUT, 'created_at' => '2026-12-03 10:00:00']);

        HisabiServer::tool(UpdateTransaction::class, ['id' => $refund->id, 'amount' => 45, 'account' => 'Everyday'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.account' => 'Everyday', 'transaction.direction' => 'out', 'transaction.amount' => -45]);

        $this->assertSame(-45.0, $refund->fresh()->amount);
        $this->assertSame('out', $refund->fresh()->direction);
        $this->assertSame($this->everyday->id, $refund->fresh()->account_id);
    }

    public function test_moving_an_unmatched_transaction_onto_an_account_recovers_its_credited_direction_from_its_sms(): void
    {
        $transaction = $this->spend(null, 25, '2026-12-03 10:00:00');
        Sms::create([
            'body' => 'Cashback of AED 25.00 has been credited into your account',
            'meta' => ['body' => '{brand} of AED {amount} has been credited into ', 'data' => ['brand' => 'Cashback', 'amount' => '25.00']],
            'transaction_id' => $transaction->id,
        ]);

        // An "out" row with no account, read from the SMS's own credit template: putting it on an account should recover
        // "in" (TransactionService::update() re-reading the stored template, as AccountService::assignPast() already does)
        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'account' => 'Everyday'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.account' => 'Everyday', 'transaction.direction' => 'in']);

        $this->assertSame('in', $transaction->fresh()->direction);
    }

    public function test_changing_the_account_refuses_a_closed_one_unless_it_is_on_it_already(): void
    {
        $this->visa->update(['closed_on' => '2026-11-30']);
        $onVisa = $this->spend($this->visa, 45, '2026-11-20 10:00:00');
        $other = $this->spend(null, 20, '2026-12-03 10:00:00');

        HisabiServer::tool(UpdateTransaction::class, ['id' => $other->id, 'account' => 'Visa'])->assertHasErrors(['Visa was closed on 2026-11-30']);
        HisabiServer::tool(UpdateTransaction::class, ['id' => $onVisa->id, 'account' => 'Visa', 'note' => 'Last one'])->assertOk();

        $this->assertNull($other->fresh()->account_id);
    }

    public function test_undoing_a_move_is_refused_once_the_account_it_came_from_is_gone(): void
    {
        $old = Account::factory()->create(['name' => 'Old']);
        $transaction = $this->spend($old, 45, '2026-12-03 10:00:00');
        $group = $this->value(HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'account' => 'Everyday'])->assertOk(), 'change.group');
        $old->delete();

        HisabiServer::tool(UndoChange::class, ['group' => $group])
            ->assertHasErrors(["Account {$old->id} has been deleted since, so Transaction {$transaction->id} can't come back."]);
        $this->assertSame($this->everyday->id, $transaction->fresh()->account_id);
    }

    public function test_moving_a_transaction_moves_the_check_read_from_its_sms_and_undo_puts_it_back(): void
    {
        $joint = Account::factory()->create(['name' => 'Joint', 'kind' => Account::CURRENT]);
        $transaction = $this->readSms('Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.');
        $check = BalanceCheck::sole();
        $check->update(['accepted_at' => '2026-12-19 08:00:00']);
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'account' => 'Joint'])->assertOk(), 'change.group');

        $this->assertSame([$joint->id, 3210.4, null], [$check->fresh()->account_id, $check->fresh()->balance, $check->fresh()->accepted_at]);

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_moving_a_transaction_to_no_account_removes_its_check_and_undo_brings_it_back(): void
    {
        $transaction = $this->readSms('Purchase of AED 47.35 with Debit Card ending 4821 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.');
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'account' => 'none'])->assertOk(), 'change.group');
        $this->assertSame(0, BalanceCheck::count());

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_putting_a_transaction_on_an_account_reads_its_check_and_undo_takes_it_away(): void
    {
        $transaction = $this->readSms('Purchase of AED 47.35 with Debit Card ending 7777 at CORNER BAKERY LL, DUBAI. Avl Balance is AED 3,210.40.');
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'account' => 'Everyday'])->assertOk(), 'change.group');
        $this->assertSame([$this->everyday->id, 3210.4], [BalanceCheck::sole()->account_id, BalanceCheck::sole()->balance]);

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_finding_transactions_by_account_name_id_or_none(): void
    {
        $everyday = $this->spend($this->everyday, 45, '2026-12-03 10:00:00');
        $visa = $this->spend($this->visa, 20, '2026-12-04 10:00:00');
        $none = $this->spend(null, 9, '2026-12-05 10:00:00');
        $ids = fn (array $arguments) => array_column($this->value(HisabiServer::tool(FindTransactions::class, $arguments)->assertOk(), 'transactions'), 'id');

        $this->assertSame([$everyday->id], $ids(['account' => 'everyday']));
        $this->assertSame([$visa->id], $ids(['account' => (string) $this->visa->id]));
        $this->assertSame([$none->id], $ids(['account' => 'none']));
        $this->assertSame([$none->id, $visa->id, $everyday->id], $ids([]));

        HisabiServer::tool(FindTransactions::class, ['account' => 'Visa'])
            ->assertStructuredContentPaths(['transactions.0.account' => 'Visa', 'transactions.0.direction' => 'out']);
        HisabiServer::tool(FindTransactions::class, ['account' => 'Savings jar'])->assertHasErrors(['No account matches "Savings jar".']);
    }

    public function test_listing_transactions_by_account(): void
    {
        $this->spend($this->everyday, 45, '2026-12-03 10:00:00');
        $this->spend($this->visa, 20, '2026-12-04 10:00:00');
        $this->spend(null, 9, '2026-12-05 10:00:00');

        HisabiServer::tool(Transactions::class, ['from' => '2026-12-01', 'to' => '2026-12-20', 'account' => 'Visa'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'account' => 'Visa',
                'count' => 1,
                'total' => 20,
                'transactions.0.account' => 'Visa',
                'transactions.0.direction' => 'out',
            ]);

        HisabiServer::tool(Transactions::class, ['from' => '2026-12-01', 'to' => '2026-12-20', 'account' => 'none'])
            ->assertOk()
            ->assertStructuredContentPaths(['account' => 'none', 'count' => 1, 'total' => 9, 'transactions.0.account' => null]);
    }

    public function test_an_accounts_balance_as_its_bank_shows_it_with_its_month_ends(): void
    {
        BalanceCheck::create(['account_id' => $this->everyday->id, 'at' => '2026-10-31 23:59:59', 'balance' => 3000, 'source' => BalanceCheck::TYPED]);
        $this->spend($this->everyday, 500, '2026-11-15 10:00:00');
        $this->spend($this->everyday, 300, '2026-12-03 10:00:00');
        $this->spend($this->visa, 120, '2026-12-05 10:00:00');

        HisabiServer::tool(Balance::class, ['account' => 'Everyday'])
            ->assertOk()
            ->assertStructuredContentCount(12, 'month_ends')
            ->assertStructuredContentPaths([
                'account' => 'Everyday',
                'is_debt' => false,
                'balance' => 2200,
                'change_this_month' => '300 less than at the start of December',
                'month_ends.9' => ['month' => '2026-10', 'balance' => 3000],
                'month_ends.10' => ['month' => '2026-11', 'balance' => 2500],
                'month_ends.11' => ['month' => '2026-12', 'balance' => 2200],
            ]);

        HisabiServer::tool(Balance::class, ['account' => 'Visa'])
            ->assertOk()
            ->assertStructuredContentPaths(['account' => 'Visa', 'is_debt' => true, 'balance' => 120]);

        HisabiServer::tool(Balance::class, ['account' => 'none'])->assertHasErrors(['Give one account by its name or id']);
        // The kinds still work
        HisabiServer::tool(Balance::class, ['kind' => 'cash'])->assertOk()->assertStructuredContentPaths(['kind' => 'cash', 'from' => 'accounts', 'balance' => 2200]);
    }

    public function test_the_overview_lists_new_numbers_and_transactions_on_no_account(): void
    {
        $unknown = $this->spend(null, 25, '2026-12-03 10:00:00');
        Sms::create(['body' => 'SMS', 'meta' => ['body' => 'template', 'data' => ['card' => 'Debit Card ending 5566']], 'transaction_id' => $unknown->id]);
        $this->spend(null, 10, '2026-12-04 10:00:00');
        $this->spend($this->everyday, 10, '2026-12-04 10:00:00');

        HisabiServer::tool(Overview::class, [])
            ->assertOk()
            ->assertStructuredContentPath('needs_you', [
                ['kind' => 'new_numbers', 'count' => 1, 'numbers' => [['number' => '5566', 'transactions' => 1, 'latest_brand' => 'Corner Shop', 'latest_date' => '2026-12-03']]],
                ['kind' => 'transactions_without_account', 'count' => 2],
            ]);
    }

    public function test_the_overview_says_nothing_about_accounts_before_there_are_any(): void
    {
        Account::query()->delete();
        $this->spend(null, 10, '2026-12-04 10:00:00');

        HisabiServer::tool(Overview::class, [])->assertOk()->assertStructuredContentPath('needs_you', []);
    }

    // A bank SMS read as a synced or pasted one is, with the check its balance gives
    private function readSms(string $message): Transaction
    {
        $sms = app(SmsTransactionProcessor::class)->process($message, '2026-12-18 10:15:00')->sole();

        return Transaction::query()->findOrFail($sms->transaction_id);
    }

    private function spend(?Account $account, float $amount, string $at): Transaction
    {
        return Transaction::factory()->create([
            'brand_id' => $this->shop->id,
            'account_id' => $account?->id,
            'direction' => Transaction::OUT,
            'amount' => $amount,
            'note' => null,
            'created_at' => $at,
        ]);
    }
}
