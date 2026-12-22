<?php

namespace Tests\Feature\AI\Mcp;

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

        HisabiServer::tool(AddTransaction::class, ['amount' => 20, 'brand' => 'Corner Shop', 'date' => '2026-12-04', 'account' => (string) $this->visa->id, 'direction' => 'in'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.account' => 'Visa', 'transaction.direction' => 'in']);

        $this->assertSame([$this->everyday->id, $this->visa->id], Transaction::query()->orderBy('id')->pluck('account_id')->all());
        $this->assertSame(['out', 'in'], Transaction::query()->orderBy('id')->pluck('direction')->all());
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

        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'direction' => 'in'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.direction' => 'in', 'change.summary' => 'Changed 45.00 at Corner Shop to money in']);

        // Set otherwise than its brand's, it stays when the brand changes
        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'brand' => 'Acme Payroll'])->assertOk();
        $this->assertSame('in', $transaction->fresh()->direction);

        // Back on an expense brand from an income one, which it matched, it turns out
        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'brand' => 'Corner Shop'])->assertOk();
        $this->assertSame('out', $transaction->fresh()->direction);

        // Unless the direction is given
        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'brand' => 'Acme Payroll', 'direction' => 'out'])->assertOk();
        $this->assertSame('out', $transaction->fresh()->direction);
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
