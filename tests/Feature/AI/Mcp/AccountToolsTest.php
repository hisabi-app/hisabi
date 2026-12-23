<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\AddBalanceCheck;
use App\Domains\AI\Mcp\Tools\Balance;
use App\Domains\AI\Mcp\Tools\CloseAccount;
use App\Domains\AI\Mcp\Tools\ConfirmDelete;
use App\Domains\AI\Mcp\Tools\CreateAccount;
use App\Domains\AI\Mcp\Tools\DeleteAccount;
use App\Domains\AI\Mcp\Tools\ListAccounts;
use App\Domains\AI\Mcp\Tools\UndoChange;
use App\Domains\AI\Mcp\Tools\UpdateAccount;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Goal\Models\Goal;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Accounts from an AI app: listing them with their balances, and adding, changing, closing and deleting them (deletes in
 * two steps) and setting their balances, each logged as a change and undone exactly. Every number here is invented.
 */
class AccountToolsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Brand $shop;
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
        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT, 'numbers' => ['4821']]);
        BalanceCheck::create(['account_id' => $this->everyday->id, 'at' => '2026-12-01 23:59:59', 'balance' => 5000, 'source' => BalanceCheck::TYPED]);
        $this->visa = Account::factory()->create(['name' => 'Visa', 'kind' => Account::CREDIT_CARD, 'numbers' => ['7070'], 'credit_limit' => 20000, 'statement_day' => 24, 'due_day' => 5]);
        $this->spend($this->everyday, 45, '2026-12-03 10:00:00');
        $this->spend($this->visa, 120, '2026-12-05 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // list_accounts

    public function test_it_lists_every_account_with_its_balance_as_the_bank_shows_it_open_ones_first(): void
    {
        Account::factory()->create(['name' => 'Old savings', 'kind' => Account::SAVINGS, 'closed_on' => '2026-06-30', 'exclude_from_totals' => true]);

        HisabiServer::tool(ListAccounts::class, [])
            ->assertOk()
            ->assertStructuredContentPaths([
                'accounts.0' => [
                    'id' => $this->everyday->id, 'name' => 'Everyday', 'kind' => 'current', 'group' => 'Cash and bank', 'currency' => 'AED',
                    'balance' => 4955, 'balance_main' => 4955, 'is_debt' => false, 'numbers' => ['4821'], 'credit_limit' => null, 'statement_day' => null, 'due_day' => null,
                    'exclude_from_totals' => false, 'closed_on' => null, 'off_by' => null, 'due' => null,
                ],
                'accounts.1' => [
                    'id' => $this->visa->id, 'name' => 'Visa', 'kind' => 'credit_card', 'group' => 'Cards', 'currency' => 'AED',
                    'balance' => 120, 'balance_main' => 120, 'is_debt' => true, 'numbers' => ['7070'], 'credit_limit' => 20000, 'statement_day' => 24, 'due_day' => 5,
                    'exclude_from_totals' => false, 'closed_on' => null, 'off_by' => null, 'due' => null,
                ],
                'accounts.2.name' => 'Old savings',
                'accounts.2.closed_on' => '2026-06-30',
                'accounts.2.exclude_from_totals' => true,
                'currency' => 'AED',
            ]);
    }

    public function test_listing_accounts_says_what_each_is_off_by_and_what_a_card_has_due(): void
    {
        // Visa owed 120 at its statement on 24 December, due on 5 January: four days from the 1st
        Carbon::setTestNow('2027-01-01 10:00:00');
        $spent = $this->spend($this->everyday, 45, '2026-12-28 10:00:00');
        BalanceCheck::create(['account_id' => $this->everyday->id, 'at' => '2026-12-28 10:00:00', 'transaction_id' => $spent->id, 'balance' => 4886.6, 'source' => BalanceCheck::SMS]);

        HisabiServer::tool(ListAccounts::class, [])
            ->assertOk()
            ->assertStructuredContentPaths([
                'accounts.0.off_by' => ['day' => '2026-12-28', 'bank' => 4886.6, 'hisabi' => 4910, 'difference' => -23.4],
                'accounts.0.due' => null,
                'accounts.1.off_by' => null,
                'accounts.1.due' => ['amount' => 120, 'on' => '2027-01-05'],
            ]);
    }

    public function test_listing_accounts_takes_the_same_queries_however_many_there_are(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            HisabiServer::tool(ListAccounts::class, [])->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $two = $queries();

        foreach ([Account::SAVINGS, Account::LOAN, Account::INVESTMENT, Account::CASH] as $kind) {
            $account = Account::factory()->create(['kind' => $kind]);
            BalanceCheck::create(['account_id' => $account->id, 'at' => '2026-12-01 23:59:59', 'balance' => 100, 'source' => BalanceCheck::TYPED]);
            $this->spend($account, 5, '2026-12-02 10:00:00');
        }

        $this->assertSame($two, $queries());
    }

    // create_account

    public function test_it_adds_an_account_with_its_starting_balance_and_undo_takes_both_away(): void
    {
        $before = $this->snapshot();

        $response = HisabiServer::tool(CreateAccount::class, [
            'name' => 'Rainy day', 'kind' => 'savings', 'numbers' => ['3355'], 'balance' => 12000.5, 'on' => '2026-12-18',
        ])->assertOk()->assertStructuredContentPaths([
            'account.name' => 'Rainy day',
            'account.kind' => 'savings',
            'account.numbers' => ['3355'],
            'account.balance' => 12000.5,
            'change.summary' => 'Added the account Rainy day (savings)',
            'currency' => 'AED',
        ]);

        $account = Account::query()->where('name', 'Rainy day')->sole();
        $check = BalanceCheck::query()->where('account_id', $account->id)->sole();
        $this->assertSame(BalanceCheck::AI, $check->source);
        $this->assertSame('2026-12-18 23:59:59', $check->at->format('Y-m-d H:i:s'));
        $this->assertSame('Claude', $this->lastChange()->getProperty('app'));

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_a_new_account_says_how_many_earlier_transactions_name_its_numbers_and_leaves_them(): void
    {
        $earlier = $this->spend(null, 30, '2026-12-02 10:00:00');
        DB::table('sms')->insert(['body' => 'SMS', 'meta' => json_encode(['body' => 'template', 'data' => ['card' => 'Debit Card ending 3355']]), 'transaction_id' => $earlier->id, 'fingerprint' => 'x']);

        HisabiServer::tool(CreateAccount::class, ['name' => 'Rainy day', 'kind' => 'savings', 'numbers' => ['3355']])
            ->assertOk()
            ->assertStructuredContentPath('earlier_transactions.count', 1);

        $this->assertNull($earlier->fresh()->account_id);
    }

    public function test_a_new_account_needs_a_name_a_kind_proper_numbers_and_a_day_for_its_balance(): void
    {
        $before = $this->snapshot();

        foreach ([
            [['kind' => 'savings'], 'Give the account a name'],
            [['name' => 'Rainy day', 'kind' => 'piggy bank'], 'The kind is one of current, savings'],
            [['name' => 'Rainy day', 'kind' => 'savings', 'numbers' => ['12']], 'A card or account number is 3 to 6 digits'],
            [['name' => 'Rainy day', 'kind' => 'savings', 'numbers' => ['4821']], '4821 is already on Everyday.'],
            [['name' => 'Rainy day', 'kind' => 'savings', 'balance' => 100], 'Give the day the balance was true (on)'],
            [['name' => 'Rainy day', 'kind' => 'savings', 'balance' => 100, 'on' => '2027-01-05'], '2027-01-05 is in the future.'],
            [['name' => 'Rainy day', 'kind' => 'savings', 'balance' => 100, 'on' => '2026-12-18', 'time' => '9pm'], 'The time is HH:MM'],
        ] as [$arguments, $error]) {
            HisabiServer::tool(CreateAccount::class, $arguments)->assertHasErrors([$error]);
        }

        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
    }

    public function test_undoing_a_new_account_is_refused_once_a_transaction_is_on_it(): void
    {
        $group = $this->value(HisabiServer::tool(CreateAccount::class, ['name' => 'Rainy day', 'kind' => 'savings'])->assertOk(), 'change.group');
        $account = Account::query()->where('name', 'Rainy day')->sole();
        $this->spend($account, 10, '2026-12-19 10:00:00');

        HisabiServer::tool(UndoChange::class, ['group' => $group])
            ->assertHasErrors(["That change can't be undone: Account {$account->id} is used by other transactions now."]);
        $this->assertNotNull($account->fresh());
    }

    public function test_it_adds_an_other_asset_listed_under_other_assets_and_counted_in_net_worth_only(): void
    {
        $before = $this->snapshot();

        $response = HisabiServer::tool(CreateAccount::class, ['name' => 'Rent deposit', 'kind' => 'other', 'balance' => 5000, 'on' => '2026-12-18'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'account.kind' => 'other',
                'account.group' => 'Other assets',
                'account.balance' => 5000,
                'account.is_debt' => false,
                'change.summary' => 'Added the account Rent deposit (other asset)',
            ]);

        // After Everyday and Visa: other assets come after the cards
        HisabiServer::tool(ListAccounts::class, [])
            ->assertOk()
            ->assertStructuredContentPaths(['accounts.2.name' => 'Rent deposit', 'accounts.2.kind' => 'other', 'accounts.2.group' => 'Other assets']);
        // 4,955 on Everyday and the 5,000 deposit, less 120 owed on Visa; cash is Everyday alone
        HisabiServer::tool(Balance::class, ['kind' => 'net_worth'])->assertOk()->assertStructuredContentPaths(['from' => 'accounts', 'balance' => 9835]);
        HisabiServer::tool(Balance::class, ['kind' => 'cash'])->assertOk()->assertStructuredContentPaths(['from' => 'accounts', 'balance' => 4955]);
        HisabiServer::tool(Balance::class, ['kind' => 'savings'])->assertOk()->assertStructuredContentPaths(['from' => 'accounts', 'balance' => 0]);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();
        $this->assertEquals($before, $this->snapshot());
    }

    // update_account

    // B6: a card's SMS checks are read against its credit_limit (meta.available kept, the limit it was read with);
    // changing the limit re-reads every one of them against the new limit, and undo puts them back exactly
    public function test_changing_a_cards_limit_re_reads_its_sms_checks_and_undo_restores_them(): void
    {
        // Read with the old 20,000 limit: 19,900 available, 100 owed
        $check = BalanceCheck::create([
            'account_id' => $this->visa->id,
            'at' => '2026-12-06 10:00:00',
            'balance' => 100,
            'source' => BalanceCheck::SMS,
            'meta' => ['available' => 19900, 'limit' => 20000],
        ]);
        $before = $this->snapshot();

        $response = HisabiServer::tool(UpdateAccount::class, ['account' => 'Visa', 'credit_limit' => 25000])
            ->assertOk()
            ->assertStructuredContentPath('account.credit_limit', 25000);

        // Re-read against the new limit: 25,000 − 19,900 owed
        $this->assertSame(5100.0, $check->fresh()->balance);
        $this->assertSame(25000.0, (float) $check->fresh()->meta['limit']);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();

        $this->assertEquals($before, $this->snapshot());
        $this->assertSame(100.0, $check->fresh()->balance);
        $this->assertSame(20000.0, $this->visa->fresh()->credit_limit);
    }

    public function test_an_account_kept_as_property_becomes_an_other_asset_and_undo_puts_it_back(): void
    {
        $fees = Account::factory()->create(['name' => 'School fees paid ahead', 'kind' => Account::PROPERTY]);
        BalanceCheck::create(['account_id' => $fees->id, 'at' => '2026-12-01 23:59:59', 'balance' => 12000, 'source' => BalanceCheck::TYPED]);
        $before = $this->snapshot();

        $response = HisabiServer::tool(UpdateAccount::class, ['account' => 'School fees paid ahead', 'kind' => 'other'])
            ->assertOk()
            ->assertStructuredContentPaths(['account.kind' => 'other', 'account.group' => 'Other assets', 'account.balance' => 12000]);

        $this->assertSame(Account::OTHER, $fees->fresh()->kind);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();
        $this->assertEquals($before, $this->snapshot());
        $this->assertSame(Account::PROPERTY, $fees->fresh()->kind);
    }

    public function test_it_renames_an_account_and_adds_and_removes_numbers_never_replacing_them(): void
    {
        $this->everyday->update(['numbers' => ['4821', '1290']]);
        $before = $this->snapshot();

        $rename = HisabiServer::tool(UpdateAccount::class, ['account' => 'everyday', 'name' => 'Daily'])
            ->assertOk()
            ->assertStructuredContentPaths(['account.name' => 'Daily', 'account.numbers' => ['4821', '1290'], 'change.summary' => 'Renamed the account Everyday to Daily']);

        $numbers = HisabiServer::tool(UpdateAccount::class, ['id' => $this->everyday->id, 'add_numbers' => ['3355'], 'remove_numbers' => ['1290']])
            ->assertOk()
            ->assertStructuredContentPaths(['account.numbers' => ['4821', '3355'], 'change.summary' => 'Changed the account Daily']);

        $this->assertSame(['4821', '3355'], $this->everyday->fresh()->numbers);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($numbers, 'change.group')])->assertOk();
        HisabiServer::tool(UndoChange::class, ['group' => $this->value($rename, 'change.group')])->assertOk();
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_updating_an_account_changes_only_what_is_given_and_null_clears_a_card_field(): void
    {
        HisabiServer::tool(UpdateAccount::class, ['account' => 'Visa', 'credit_limit' => null, 'due_day' => 10, 'exclude_from_totals' => true])
            ->assertOk()
            ->assertStructuredContentPaths([
                'account.credit_limit' => null,
                'account.statement_day' => 24,
                'account.due_day' => 10,
                'account.exclude_from_totals' => true,
                'account.numbers' => ['7070'],
                'account.name' => 'Visa',
            ]);
    }

    public function test_updating_an_account_refuses_what_it_cannot_do(): void
    {
        $before = $this->snapshot();

        foreach ([
            [['account' => 'Everyday'], 'Give at least one of name, kind'],
            [['account' => 'Everyday', 'remove_numbers' => ['9999']], "9999 isn't on Everyday."],
            [['account' => 'Everyday', 'add_numbers' => ['7070']], '7070 is already on Visa.'],
            [['account' => 'Everyday', 'add_numbers' => ['12ab']], 'A card or account number is 3 to 6 digits'],
            [['account' => 'Evryday Spending Acount', 'name' => 'Daily'], 'No account matches "Evryday Spending Acount".'],
            [['id' => 999, 'name' => 'Daily'], 'No account has id 999.'],
            [['name' => 'Daily'], 'Give the account\'s name or id'],
        ] as [$arguments, $error]) {
            HisabiServer::tool(UpdateAccount::class, $arguments)->assertHasErrors([$error]);
        }

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_an_unknown_account_name_comes_back_with_the_closest_ones(): void
    {
        HisabiServer::tool(UpdateAccount::class, ['account' => 'Vsia card', 'name' => 'x'])
            ->assertHasErrors(['No account matches "Vsia card". The closest: Visa']);
    }

    public function test_undoing_a_removed_number_is_refused_once_another_account_has_taken_it(): void
    {
        $response = HisabiServer::tool(UpdateAccount::class, ['account' => 'everyday', 'remove_numbers' => ['4821']])
            ->assertOk()
            ->assertStructuredContentPath('account.numbers', []);

        $newVisa = Account::factory()->create(['name' => 'New Visa', 'kind' => Account::CREDIT_CARD, 'numbers' => ['4821']]);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])
            ->assertHasErrors(["That change can't be undone: 4821 is on New Visa now, so Everyday can't take it back."]);

        $this->assertSame([], $this->everyday->fresh()->numbers);
        $this->assertSame(['4821'], $newVisa->fresh()->numbers);
    }

    public function test_undoing_a_removed_number_still_works_when_no_other_account_took_it(): void
    {
        $before = $this->snapshot();

        $response = HisabiServer::tool(UpdateAccount::class, ['account' => 'everyday', 'remove_numbers' => ['4821']])->assertOk();

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();
        $this->assertEquals($before, $this->snapshot());
        $this->assertSame(['4821'], $this->everyday->fresh()->numbers);
    }

    // close_account

    public function test_it_closes_an_account_and_undo_opens_it_again(): void
    {
        $before = $this->snapshot();

        $response = HisabiServer::tool(CloseAccount::class, ['account' => 'Visa', 'on' => '2026-12-15'])
            ->assertOk()
            ->assertStructuredContentPaths(['account.closed_on' => '2026-12-15', 'change.summary' => 'Closed the account Visa on 15 Dec']);

        $this->assertTrue($this->visa->fresh()->isClosed());
        HisabiServer::tool(CloseAccount::class, ['id' => $this->visa->id])->assertHasErrors(['Visa was closed on 2026-12-15 already.']);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_closing_refuses_a_day_in_the_future(): void
    {
        HisabiServer::tool(CloseAccount::class, ['account' => 'Visa', 'on' => '2027-01-01'])->assertHasErrors(['2027-01-01 is in the future.']);
        $this->assertFalse($this->visa->fresh()->isClosed());
    }

    // add_balance_check

    public function test_it_sets_a_balance_on_a_day_and_the_balance_runs_from_there(): void
    {
        $before = $this->snapshot();

        $response = HisabiServer::tool(AddBalanceCheck::class, ['account' => 'Everyday', 'balance' => 4000, 'on' => '2026-12-10'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'account.balance' => 4000,
                'change.summary' => "Set Everyday's balance to 4,000.00 on 10 Dec",
            ]);

        $check = BalanceCheck::query()->where('account_id', $this->everyday->id)->latest('id')->first();
        $this->assertSame(BalanceCheck::AI, $check->source);
        $this->assertSame('2026-12-10 23:59:59', $check->at->format('Y-m-d H:i:s'));

        // A spend after it counts from it
        $this->spend($this->everyday, 100, '2026-12-11 10:00:00');
        HisabiServer::tool(ListAccounts::class, [])->assertStructuredContentPath('accounts.0.balance', 3900);

        Transaction::query()->where('created_at', '2026-12-11 10:00:00')->delete();
        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_a_balance_at_a_time_today_lets_later_transactions_count(): void
    {
        HisabiServer::tool(AddBalanceCheck::class, ['account' => 'Visa', 'balance' => 300, 'on' => '2026-12-20', 'time' => '09:30'])
            ->assertOk()
            ->assertStructuredContentPaths(['change.summary' => "Set what's owed on Visa to 300.00 on 20 Dec", 'account.balance' => 300]);

        $this->assertSame('2026-12-20 09:30:00', BalanceCheck::query()->where('account_id', $this->visa->id)->sole()->at->format('Y-m-d H:i:s'));
        $this->spend($this->visa, 50, '2026-12-20 09:45:00');

        HisabiServer::tool(ListAccounts::class, [])->assertStructuredContentPath('accounts.1.balance', 350);
    }

    public function test_a_balance_needs_an_amount_and_a_day_not_in_the_future(): void
    {
        HisabiServer::tool(AddBalanceCheck::class, ['account' => 'Everyday', 'on' => '2026-12-10'])->assertHasErrors(['Give the balance as the bank shows it']);
        HisabiServer::tool(AddBalanceCheck::class, ['account' => 'Everyday', 'balance' => 10])->assertHasErrors(['Give the day the balance was true']);
        HisabiServer::tool(AddBalanceCheck::class, ['account' => 'Everyday', 'balance' => 10, 'on' => '2026-12-22'])->assertHasErrors(['2026-12-22 is in the future.']);
        // Today anywhere is never the future: just past midnight east of UTC, the 21st has started
        HisabiServer::tool(AddBalanceCheck::class, ['account' => 'Everyday', 'balance' => 10, 'on' => '2026-12-21'])->assertOk();
    }

    // delete_account

    public function test_delete_account_changes_nothing_and_says_what_its_transactions_are_left_with(): void
    {
        $before = $this->snapshot();

        $response = HisabiServer::tool(DeleteAccount::class, ['account' => 'everyday'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'would_delete' => 'the account Everyday (current), with 1 transaction and 1 balance check',
                'account.id' => $this->everyday->id,
                'leaves' => 'Its transaction stays, on no account: Needs you lists them, and they count in spending and income as before.',
            ]);

        $this->assertTrue(Str::isUuid($this->value($response, 'confirmation_id')));
        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
    }

    public function test_confirming_an_account_delete_and_undoing_it_brings_back_the_account_its_checks_and_its_transactions(): void
    {
        $second = $this->spend($this->everyday, 60, '2026-12-08 10:00:00');
        BalanceCheck::create(['account_id' => $this->everyday->id, 'at' => '2026-12-09 23:59:59', 'balance' => 4800, 'source' => BalanceCheck::TYPED]);
        $before = $this->snapshot();

        $confirmed = HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($this->everyday)])
            ->assertOk()
            ->assertStructuredContentPaths([
                'deleted' => 'the account Everyday (current), with 2 transactions and 2 balance checks',
                'change.summary' => 'Deleted the account Everyday (2 transactions are now on no account)',
            ]);

        $this->assertNull(Account::find($this->everyday->id));
        $this->assertNull($second->fresh()->account_id);
        $this->assertSame(0, BalanceCheck::query()->where('account_id', $this->everyday->id)->count());

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($confirmed, 'change.group')])->assertOk();

        $this->assertEquals($before, $this->snapshot());
        $this->assertSame($this->everyday->id, $second->fresh()->account_id);
        HisabiServer::tool(ListAccounts::class, [])->assertStructuredContentPath('accounts.0.balance', 4800);
    }

    public function test_deleting_an_account_takes_it_off_its_goals_and_undo_puts_it_back_on_them(): void
    {
        $goal = Goal::factory()->create(['name' => 'Rainy day', 'amount' => 10000, 'starts_on' => '2026-12-01', 'due_on' => '2027-06-30']);
        $goal->accounts()->attach($this->everyday->id);
        $before = $this->snapshot();

        $confirmed = HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($this->everyday)])->assertOk();

        $this->assertSame(0, DB::table('goal_account')->count());

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($confirmed, 'change.group')])->assertOk();

        $this->assertEquals($before, $this->snapshot());
        $this->assertSame([$this->everyday->id], $goal->accounts()->pluck('accounts.id')->all());
    }

    public function test_undoing_a_deleted_account_is_refused_once_another_account_has_taken_its_number(): void
    {
        $confirmed = HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($this->everyday)])->assertOk();

        $newVisa = Account::factory()->create(['name' => 'New Visa', 'kind' => Account::CREDIT_CARD, 'numbers' => ['4821']]);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($confirmed, 'change.group')])
            ->assertHasErrors(["That change can't be undone: 4821 is on New Visa now, so Everyday can't take it back."]);

        $this->assertNull(Account::query()->where('name', 'Everyday')->first());
        $this->assertSame(['4821'], $newVisa->fresh()->numbers);
    }

    public function test_undoing_a_deleted_account_is_refused_once_an_sms_of_its_checks_was_read_onto_another_account(): void
    {
        // A check read from an SMS whose transaction was moved to another account by hand since
        $joint = Account::factory()->create(['name' => 'Joint']);
        $spent = $this->spend($joint, 60, '2026-12-08 10:00:00');
        $sms = Sms::factory()->create(['body' => 'Purchase of AED 60.00 with Debit Card ending 4821 at CORNER SHOP, DUBAI. Avl Balance is AED 4,895.00.', 'transaction_id' => $spent->id]);
        BalanceCheck::create(['account_id' => $this->everyday->id, 'at' => '2026-12-08 10:00:00', 'transaction_id' => $spent->id, 'balance' => 4895, 'source' => BalanceCheck::SMS, 'sms_id' => $sms->id]);
        $confirmed = HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($this->everyday)])->assertOk();

        // Read again, onto the account its transaction is on: one check per SMS
        $this->artisan('hisabi:accounts:read-balances')->expectsOutput('Added 1 balance check from stored SMS.')->assertSuccessful();

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($confirmed, 'change.group')])
            ->assertHasErrors(["Sms {$sms->id} is on another balance check now."]);

        $this->assertNull(Account::query()->where('name', 'Everyday')->first());
        $this->assertSame([$joint->id], BalanceCheck::query()->where('sms_id', $sms->id)->pluck('account_id')->all());
    }

    public function test_confirming_an_account_delete_refuses_one_that_changed_since(): void
    {
        $confirmation = $this->askToDelete($this->everyday);
        // A new SMS lands on it before the person agreed
        $this->spend($this->everyday, 10, '2026-12-19 10:00:00');

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertHasErrors(["That account has changed since: it's now the account Everyday (current), with 2 transactions and 1 balance check."]);
        $this->assertNotNull($this->everyday->fresh());
        $this->assertNull($this->lastChange());
    }

    private function askToDelete(Account $account): string
    {
        return $this->value(HisabiServer::tool(DeleteAccount::class, ['id' => $account->id])->assertOk(), 'confirmation_id');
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
