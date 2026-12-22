<?php

namespace Tests\Feature\Api\V1;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * /api/v1/accounts and its pieces, with made-up accounts and numbers.
 */
class AccountControllerTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT_KEYS = [
        'id', 'name', 'kind', 'group', 'currency', 'numbers', 'is_debt', 'valued_by_hand', 'balance', 'shown', 'balance_main', 'rate',
        'credit_limit', 'available', 'statement_day', 'due_day', 'exclude_from_totals', 'closed_on', 'position', 'has_checks',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-20 12:00:00');
        $this->actingAs(User::factory()->create());
    }

    public function test_guests_get_nothing(): void
    {
        auth()->logout();

        $this->getJson('/api/v1/accounts')->assertUnauthorized();
        $this->postJson('/api/v1/accounts', ['name' => 'Everyday', 'kind' => 'current'])->assertUnauthorized();
    }

    public function test_with_no_accounts_the_list_is_empty(): void
    {
        $this->getJson('/api/v1/accounts')
            ->assertOk()
            ->assertExactJson(['currency' => 'AED', 'net_worth' => 0, 'groups' => [], 'closed' => []]);
    }

    public function test_the_list_groups_open_accounts_in_order_with_totals_and_keeps_closed_ones_apart(): void
    {
        $everyday = $this->account(['name' => 'Everyday', 'kind' => Account::CURRENT, 'numbers' => ['4821', '1290']], 3000);
        $rainy = $this->account(['name' => 'Rainy day', 'kind' => Account::SAVINGS, 'position' => 2], 7000);
        $travel = $this->account(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD, 'credit_limit' => 20000, 'due_day' => 5], 1200);
        $this->account(['name' => 'Cashback card', 'kind' => Account::CREDIT_CARD], 300);
        $this->account(['name' => 'Home loan', 'kind' => Account::LOAN], 50000);
        $this->account(['name' => 'Gold', 'kind' => Account::INVESTMENT, 'exclude_from_totals' => true], 999);
        $this->account(['name' => 'Old current', 'kind' => Account::CURRENT, 'closed_on' => '2026-06-01'], 0);

        $response = $this->getJson('/api/v1/accounts')->assertOk();

        $response->assertJsonPath('net_worth', 3000 + 7000 - 1200 - 300 - 50000)
            ->assertJsonPath('groups.*.key', ['cash', 'cards', 'investments', 'loans'])
            ->assertJsonPath('groups.0.label', 'Cash and bank')
            ->assertJsonPath('groups.0.total', 10000)
            ->assertJsonPath('groups.0.accounts.*.name', ['Everyday', 'Rainy day'])
            // Owed, as a positive amount
            ->assertJsonPath('groups.1.total', 1500)
            ->assertJsonPath('groups.1.accounts.*.name', ['Cashback card', 'Travel card'])
            // Left out of totals, still listed
            ->assertJsonPath('groups.2.total', 0)
            ->assertJsonPath('groups.2.accounts.0.name', 'Gold')
            ->assertJsonPath('closed.*.name', ['Old current'])
            ->assertJsonPath('closed.0.closed_on', '2026-06-01');

        $card = collect($response->json('groups.1.accounts'))->firstWhere('id', $travel->id);
        // The list's rows also say what each one is off by, and what a card has due soon
        $this->assertSame([...self::ACCOUNT_KEYS, 'off_by', 'due'], array_keys($card));
        $this->assertSame([null, null], [$card['off_by'], $card['due']]);
        $this->assertSame(['kind' => 'credit_card', 'group' => 'cards', 'is_debt' => true, 'balance' => -1200, 'shown' => 1200, 'credit_limit' => 20000, 'available' => 18800, 'due_day' => 5, 'has_checks' => true],
            array_intersect_key($card, array_flip(['kind', 'group', 'is_debt', 'balance', 'shown', 'credit_limit', 'available', 'due_day', 'has_checks'])));
        $this->assertSame(['4821', '1290'], collect($response->json('groups.0.accounts'))->firstWhere('id', $everyday->id)['numbers']);
        $this->assertFalse(collect($response->json('groups.0.accounts'))->firstWhere('id', $rainy->id)['is_debt']);
    }

    public function test_adding_an_account_with_its_starting_balance(): void
    {
        $response = $this->postJson('/api/v1/accounts', [
            'name' => 'Everyday',
            'kind' => 'current',
            'numbers' => ['4821', '1290'],
            'balance' => 3200.5,
            'on' => '2026-12-01',
        ])->assertCreated();

        $response->assertJsonPath('account.name', 'Everyday')
            ->assertJsonPath('account.currency', 'AED')
            ->assertJsonPath('account.numbers', ['4821', '1290'])
            ->assertJsonPath('account.balance', 3200.5)
            ->assertJsonPath('account.has_checks', true)
            ->assertJsonPath('past', ['count' => 0, 'elsewhere' => 0]);
        $this->assertSame(self::ACCOUNT_KEYS, array_keys($response->json('account')));

        $check = BalanceCheck::sole();
        $this->assertSame('2026-12-01 23:59:59', $check->at->format('Y-m-d H:i:s'));
        $this->assertSame(BalanceCheck::TYPED, $check->source);
    }

    public function test_a_debts_starting_balance_is_what_is_owed_and_today_without_a_day(): void
    {
        $this->postJson('/api/v1/accounts', ['name' => 'Travel card', 'kind' => 'credit_card', 'credit_limit' => 20000, 'statement_day' => 24, 'due_day' => 15, 'balance' => 1500])
            ->assertCreated()
            ->assertJsonPath('account.balance', -1500)
            ->assertJsonPath('account.shown', 1500)
            ->assertJsonPath('account.available', 18500)
            ->assertJsonPath('account.statement_day', 24);

        $this->assertSame('2026-12-20 23:59:59', BalanceCheck::sole()->at->format('Y-m-d H:i:s'));
    }

    public function test_adding_an_account_without_a_balance_makes_no_check(): void
    {
        $this->postJson('/api/v1/accounts', ['name' => 'Wallet', 'kind' => 'cash'])
            ->assertCreated()
            ->assertJsonPath('account.balance', 0)
            ->assertJsonPath('account.has_checks', false)
            ->assertJsonPath('account.numbers', []);

        $this->assertSame(0, BalanceCheck::count());
    }

    public function test_an_account_needs_a_name_a_kind_and_proper_numbers(): void
    {
        $this->postJson('/api/v1/accounts', [])->assertUnprocessable()->assertJsonValidationErrors(['name', 'kind']);
        $this->postJson('/api/v1/accounts', ['name' => 'X', 'kind' => 'crypto'])->assertUnprocessable()->assertJsonValidationErrors(['kind']);
        $this->postJson('/api/v1/accounts', ['name' => str_repeat('a', 61), 'kind' => 'cash'])->assertUnprocessable()->assertJsonValidationErrors(['name']);

        foreach (['12', '1234567', '12a4', ''] as $number) {
            $this->postJson('/api/v1/accounts', ['name' => 'X', 'kind' => 'current', 'numbers' => [$number]])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['numbers.0']);
        }

        $this->postJson('/api/v1/accounts', ['name' => 'X', 'kind' => 'credit_card', 'due_day' => 32])->assertUnprocessable()->assertJsonValidationErrors(['due_day']);
        $this->postJson('/api/v1/accounts', ['name' => 'X', 'kind' => 'current', 'on' => '01/12/2026', 'balance' => 5])->assertUnprocessable()->assertJsonValidationErrors(['on']);
        $this->assertSame(0, Account::count());
    }

    public function test_a_number_belongs_to_one_account(): void
    {
        $this->account(['name' => 'Everyday', 'numbers' => ['4821']]);

        $this->postJson('/api/v1/accounts', ['name' => 'Other', 'kind' => 'current', 'numbers' => ['4821']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['numbers' => '4821 is already on Everyday.']);
        $this->assertSame(1, Account::count());
    }

    public function test_one_account_with_its_last_check_and_counts(): void
    {
        $account = $this->account(['name' => 'Everyday'], 1000, '2026-12-01');
        $later = BalanceCheck::create(['account_id' => $account->id, 'at' => '2026-12-03 23:59:59', 'balance' => 1100, 'source' => BalanceCheck::TYPED]);
        $this->flow($account, 'out', 40, '2026-12-04 10:00:00');
        $this->flow($account, 'out', 60, '2026-12-05 10:00:00');

        $this->getJson("/api/v1/accounts/{$account->id}")
            ->assertOk()
            ->assertJsonPath('account.id', $account->id)
            ->assertJsonPath('account.balance', 1000)
            ->assertJsonPath('last_check', ['id' => $later->id, 'at' => '2026-12-03T23:59:59+00:00', 'balance' => 1100, 'source' => 'typed'])
            ->assertJsonPath('counts', ['transactions' => 2, 'checks' => 2]);

        $this->getJson('/api/v1/accounts/999')->assertNotFound();
    }

    public function test_editing_an_account_changes_only_what_is_given(): void
    {
        $account = $this->account(['name' => 'Everyday', 'kind' => Account::CREDIT_CARD, 'credit_limit' => 5000, 'numbers' => ['4821']], 100);
        $this->account(['name' => 'Other', 'numbers' => ['9076']]);

        $this->putJson("/api/v1/accounts/{$account->id}", ['name' => 'Travel card', 'credit_limit' => null])
            ->assertOk()
            ->assertJsonPath('account.name', 'Travel card')
            ->assertJsonPath('account.credit_limit', null)
            ->assertJsonPath('account.numbers', ['4821'])
            ->assertJsonPath('account.shown', 100)
            ->assertJsonPath('past', ['count' => 0, 'elsewhere' => 0]);

        $this->putJson("/api/v1/accounts/{$account->id}", ['numbers' => ['9076']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['numbers' => '9076 is already on Other.']);
        // Keeping its own number is fine
        $this->putJson("/api/v1/accounts/{$account->id}", ['numbers' => ['4821', '3307']])->assertOk()->assertJsonPath('account.numbers', ['4821', '3307']);

        $this->putJson('/api/v1/accounts/999', ['name' => 'X'])->assertNotFound();
        $this->putJson("/api/v1/accounts/{$account->id}", ['name' => ''])->assertUnprocessable();
    }

    public function test_closing_and_reopening(): void
    {
        $account = $this->account(['name' => 'Everyday'], 500);

        $this->postJson("/api/v1/accounts/{$account->id}/close", ['on' => '2026-12-15'])
            ->assertOk()
            ->assertJsonPath('account.closed_on', '2026-12-15');
        $this->getJson('/api/v1/accounts')->assertJsonPath('groups', [])->assertJsonPath('closed.0.id', $account->id)->assertJsonPath('net_worth', 0);

        $this->postJson("/api/v1/accounts/{$account->id}/reopen")->assertOk()->assertJsonPath('account.closed_on', null);

        $this->postJson("/api/v1/accounts/{$account->id}/close")->assertOk()->assertJsonPath('account.closed_on', '2026-12-20');
        $this->postJson('/api/v1/accounts/999/close')->assertNotFound();
        $this->postJson('/api/v1/accounts/999/reopen')->assertNotFound();
    }

    public function test_deleting_an_account_never_deletes_its_transactions(): void
    {
        $account = $this->account(['name' => 'Everyday', 'numbers' => ['4821']], 500);
        $this->flow($account, 'out', 40, '2026-12-04 10:00:00');
        $this->flow($account, 'in', 60, '2026-12-05 10:00:00');
        $other = $this->account(['name' => 'Other'], 100);
        $this->flow($other, 'out', 5, '2026-12-05 10:00:00');

        $this->deleteJson("/api/v1/accounts/{$account->id}")
            ->assertOk()
            ->assertExactJson(['transactions' => 2, 'checks' => 1]);

        $this->assertModelMissing($account);
        $this->assertSame(3, Transaction::count());
        $this->assertSame(2, Transaction::whereNull('account_id')->count());
        $this->assertSame(1, BalanceCheck::count());
        $this->assertSame(1, Transaction::where('account_id', $other->id)->count());
        $this->deleteJson('/api/v1/accounts/999')->assertNotFound();
    }

    public function test_adding_and_removing_a_balance_check(): void
    {
        $card = $this->account(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD]);
        $this->flow($card, 'out', 200, '2026-12-02 10:00:00');

        $response = $this->postJson("/api/v1/accounts/{$card->id}/checks", ['balance' => 750, 'on' => '2026-12-01'])
            ->assertCreated()
            ->assertJsonPath('check.balance', 750)
            ->assertJsonPath('check.source', 'typed')
            ->assertJsonPath('check.at', '2026-12-01T23:59:59+00:00')
            // Owed 750, then 200 more spent
            ->assertJsonPath('account.shown', 950);

        $this->deleteJson('/api/v1/balance-checks/' . $response->json('check.id'))
            ->assertOk()
            ->assertJsonPath('account.shown', 200);

        $this->postJson("/api/v1/accounts/{$card->id}/checks", [])->assertUnprocessable()->assertJsonValidationErrors(['balance']);
        $this->postJson('/api/v1/accounts/999/checks', ['balance' => 5])->assertNotFound();
        $this->deleteJson('/api/v1/balance-checks/999')->assertNotFound();
    }

    public function test_a_balance_typed_for_today_sits_at_that_moment_so_a_later_transaction_still_counts(): void
    {
        $account = $this->account(['name' => 'Everyday']);

        // Typed at 10:00 today, not the day's end: a transaction before it is already inside it, one after moves it
        $this->postJson("/api/v1/accounts/{$account->id}/checks", ['balance' => 5000, 'on' => '2026-12-20', 'time' => '10:00:00'])
            ->assertCreated()
            ->assertJsonPath('check.at', '2026-12-20T10:00:00+00:00');

        $this->flow($account, 'out', 10, '2026-12-20 09:00:00');
        $this->flow($account, 'out', 200, '2026-12-20 14:00:00');

        $this->getJson("/api/v1/accounts/{$account->id}")->assertOk()->assertJsonPath('account.balance', 4800);

        $series = $this->getJson("/api/v1/accounts/{$account->id}/series?period=1m")->assertOk()->json('points');
        $this->assertSame(4800, end($series)['value']);
    }

    public function test_an_accounts_own_starting_balance_typed_for_today_also_sits_at_that_moment(): void
    {
        $response = $this->postJson('/api/v1/accounts', [
            'name' => 'Everyday',
            'kind' => 'current',
            'balance' => 5000,
            'on' => '2026-12-20',
            'time' => '10:00:00',
        ])->assertCreated()->assertJsonPath('account.balance', 5000);
        $id = $response->json('account.id');

        $this->assertSame('2026-12-20 10:00:00', BalanceCheck::sole()->at->format('Y-m-d H:i:s'));

        $this->flow(Account::find($id), 'out', 200, '2026-12-20 14:00:00');

        $this->getJson("/api/v1/accounts/{$id}")->assertOk()->assertJsonPath('account.balance', 4800);
    }

    public function test_the_activity_lists_transactions_and_checks_newest_first_with_running_balances(): void
    {
        $card = $this->account(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD]);
        $brand = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => Category::factory()->create(['type' => Category::EXPENSES])->id]);
        $first = $this->flow($card, 'out', 100, '2026-12-01 10:00:00', $brand);
        $check = BalanceCheck::create(['account_id' => $card->id, 'at' => '2026-12-01 23:59:59', 'balance' => 150, 'source' => BalanceCheck::TYPED]);
        $second = $this->flow($card, 'out', 30, '2026-12-02 10:00:00');
        $payment = $this->flow($card, 'in', 80, '2026-12-03 10:00:00', Brand::factory()->create(['name' => 'Card payment', 'category_id' => null]));
        $second->update(['brand_id' => null]);

        $response = $this->getJson("/api/v1/accounts/{$card->id}/activity")->assertOk()->assertJsonPath('next', null);

        $this->assertSame(['t-' . $payment->id, 't-' . $second->id, 'c-' . $check->id, 't-' . $first->id], $response->json('items.*.key'));
        // Owed, as the card shows it: before the check, worked back from it; then 30 more spent, then 80 paid
        $this->assertSame([150, 180, 150, 100], [
            $response->json('items.3.balance_after'),
            $response->json('items.1.balance_after'),
            $response->json('items.2.balance'),
            $response->json('items.0.balance_after'),
        ]);
        $response->assertJsonPath('items.0.transaction', [
            'id' => $payment->id, 'amount' => 80, 'direction' => 'in', 'created_at' => '2026-12-03', 'note' => $payment->note,
            'brand' => ['id' => $payment->brand_id, 'name' => 'Card payment', 'category' => null],
            'transfer' => null,
        ])
            ->assertJsonPath('items.0.at', '2026-12-03T10:00:00+00:00')
            ->assertJsonPath('items.1.transaction.brand', ['id' => null, 'name' => 'No brand', 'category' => null])
            ->assertJsonPath('items.3.transaction.brand.category.type', 'EXPENSES')
            // The card's first check: nothing before it to compare with
            ->assertJsonPath('items.2', ['type' => 'check', 'key' => 'c-' . $check->id, 'id' => $check->id, 'at' => '2026-12-01T23:59:59+00:00', 'balance' => 150, 'source' => 'typed', 'state' => null, 'difference' => null]);

        $this->getJson('/api/v1/accounts/999/activity')->assertNotFound();
        $this->getJson("/api/v1/accounts/{$card->id}/activity?before=nonsense")->assertUnprocessable();
    }

    public function test_the_activity_comes_in_pages_of_fifty_that_carry_the_balance_on(): void
    {
        $account = $this->account(['name' => 'Everyday']);
        foreach (range(1, 55) as $i) {
            $this->flow($account, 'in', 10, '2026-12-01 ' . sprintf('%02d:%02d:00', intdiv($i, 60), $i % 60));
        }
        // On the older page, between its newest transaction and the newer page's oldest
        BalanceCheck::create(['account_id' => $account->id, 'at' => '2026-12-01 00:05:30', 'balance' => 1000, 'source' => BalanceCheck::TYPED]);

        $first = $this->getJson("/api/v1/accounts/{$account->id}/activity")->assertOk();
        $this->assertCount(50, $first->json('items'));
        $this->assertSame(1500, $first->json('items.0.balance_after'));
        $this->assertNotNull($first->json('next'));

        $second = $this->getJson("/api/v1/accounts/{$account->id}/activity?before=" . $first->json('next'))->assertOk();
        $second->assertJsonPath('next', null);
        $this->assertSame(['check', 'transaction', 'transaction', 'transaction', 'transaction', 'transaction'], $second->json('items.*.type'));
        // The check on this page leads into the oldest on the first: 1,000, then 10 more
        $this->assertSame(1000, $second->json('items.0.balance'));
        $this->assertSame(1010, $first->json('items.49.balance_after'));
        // Before the check, worked back from it
        $this->assertSame(1000, $second->json('items.1.balance_after'));
        $this->assertSame(960, $second->json('items.5.balance_after'));
    }

    public function test_the_balance_over_a_period(): void
    {
        $account = $this->account(['name' => 'Everyday'], 1000, '2026-12-01');
        $this->flow($account, 'out', 100, '2026-12-10 10:00:00');
        $this->flow($account, 'in', 50, '2026-12-20 09:00:00');

        $month = $this->getJson("/api/v1/accounts/{$account->id}/series?period=1m")->assertOk()->json('points');
        // From the first day it has anything, every day, ending today
        $this->assertCount(20, $month);
        $this->assertSame(['date' => '2026-12-01', 'value' => 1000], $month[0]);
        $this->assertSame(['date' => '2026-12-10', 'value' => 900], $month[9]);
        $this->assertSame(['date' => '2026-12-20', 'value' => 950], end($month));

        $year = $this->getJson("/api/v1/accounts/{$account->id}/series")->assertOk()->json('points');
        $this->assertSame([['date' => '2026-12-20', 'value' => 950]], $year);

        $this->getJson("/api/v1/accounts/{$account->id}/series?period=5y")->assertUnprocessable();
        $this->getJson('/api/v1/accounts/999/series')->assertNotFound();

        $empty = $this->account(['name' => 'Empty']);
        $this->getJson("/api/v1/accounts/{$empty->id}/series?period=all")->assertOk()->assertExactJson(['points' => []]);
    }

    public function test_a_debts_line_is_what_is_owed(): void
    {
        $card = $this->account(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD], 200, '2026-11-15');
        $this->flow($card, 'out', 300, '2026-12-02 10:00:00');

        $this->getJson("/api/v1/accounts/{$card->id}/series?period=all")
            ->assertOk()
            ->assertJsonPath('points', [['date' => '2026-11-30', 'value' => 200], ['date' => '2026-12-20', 'value' => 500]]);
    }

    public function test_net_worth_at_each_month_end(): void
    {
        $this->getJson('/api/v1/accounts/net-worth')->assertOk()->assertExactJson(['points' => []]);

        $current = $this->account(['name' => 'Everyday'], 1000, '2025-10-05');
        $this->flow($current, 'in', 500, '2026-11-05 10:00:00');
        $this->account(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD], 300, '2026-12-01');

        $year = $this->getJson('/api/v1/accounts/net-worth?period=1y')->assertOk()->json('points');
        $this->assertCount(12, $year);
        $this->assertSame(['date' => '2026-01-31', 'value' => 700], $year[0]);
        $this->assertSame(['date' => '2026-12-20', 'value' => 1200], end($year));

        $all = $this->getJson('/api/v1/accounts/net-worth?period=all')->assertOk()->json('points');
        $this->assertSame(['date' => '2025-10-31', 'value' => 700], $all[0]);
        $this->assertCount(15, $all);

        $this->getJson('/api/v1/accounts/net-worth?period=1m')->assertUnprocessable();
    }

    public function test_earlier_transactions_whose_sms_names_the_numbers(): void
    {
        $other = $this->account(['name' => 'Other card', 'numbers' => ['9076']]);
        $mine = $this->smsTransaction(['card' => 'Debit Card ending 4821']);
        $alsoMine = $this->smsTransaction(['account' => 'A/C XXX1290', 'card' => 'Debit Card ending 7777']);
        $this->smsTransaction(['card' => 'Debit Card ending 5555']);
        // The account number wins: this one is the other account's
        $this->smsTransaction(['account' => 'A/C 9076', 'card' => 'Debit Card ending 4821']);
        // Already on another account: counted, never moved
        $elsewhere = $this->smsTransaction(['card' => 'Debit Card ending 4821'], $other);

        $this->getJson('/api/v1/accounts/past?numbers[]=4821&numbers[]=1290')->assertOk()->assertExactJson(['count' => 2, 'elsewhere' => 1]);
        $this->getJson('/api/v1/accounts/past')->assertOk()->assertExactJson(['count' => 0, 'elsewhere' => 0]);
        $this->getJson('/api/v1/accounts/past?numbers[]=12')->assertUnprocessable();
        $this->getJson('/api/v1/accounts/past?numbers[]=4821&account=999')->assertUnprocessable();

        $created = $this->postJson('/api/v1/accounts', ['name' => 'Everyday', 'kind' => 'current', 'numbers' => ['4821', '1290']])
            ->assertCreated()
            ->assertJsonPath('past', ['count' => 2, 'elsewhere' => 1]);
        $id = $created->json('account.id');

        $this->postJson("/api/v1/accounts/{$id}/past")
            ->assertOk()
            ->assertJsonPath('moved', 2)
            ->assertJsonPath('account.id', $id);

        $this->assertSame($id, $mine->fresh()->account_id);
        $this->assertSame($id, $alsoMine->fresh()->account_id);
        $this->assertSame($other->id, $elsewhere->fresh()->account_id);
        // Once moved, they're on it: nothing left to offer, and editing names its own numbers
        $this->getJson("/api/v1/accounts/past?numbers[]=4821&numbers[]=1290&account={$id}")->assertExactJson(['count' => 0, 'elsewhere' => 1]);
        $this->postJson('/api/v1/accounts/999/past')->assertNotFound();
    }

    public function test_moving_past_transactions_takes_the_direction_a_new_sms_would_get_not_the_migrations_guess(): void
    {
        // Before the accounts feature, the migration could only guess from the brand: 'out' for this one (it has
        // no category), although its SMS was a credit
        $uncategorised = Brand::factory()->create(['category_id' => null]);
        $credit = Transaction::factory()->create(['brand_id' => $uncategorised->id, 'direction' => 'out', 'amount' => 120]);
        Sms::create([
            'body' => 'Refund of AED 120.00 has been credited to your account no. XXX5501 on 03/12/2026 10:00.',
            'meta' => ['body' => '{brand} of AED {amount} has been credited to your {account} on {date} {time}.', 'data' => ['account' => 'account no. XXX5501']],
            'transaction_id' => $credit->id,
        ]);

        $account = $this->account(['name' => 'Everyday', 'numbers' => ['5501']], 10000, '2026-12-01');

        $this->postJson("/api/v1/accounts/{$account->id}/past")->assertOk()->assertJsonPath('moved', 1);

        $this->assertSame($account->id, $credit->fresh()->account_id);
        $this->assertSame('in', $credit->fresh()->direction);
        // The check (10,000) plus the credit, not minus it
        $this->getJson("/api/v1/accounts/{$account->id}")->assertOk()->assertJsonPath('account.balance', 10120);
    }

    public function test_moving_past_transactions_flips_a_debit_template_landed_on_an_income_brand_to_out(): void
    {
        $income = Brand::factory()->create(['category_id' => Category::factory()->create(['type' => Category::INCOME])->id]);
        $debit = Transaction::factory()->create(['brand_id' => $income->id, 'direction' => 'in', 'amount' => 50]);
        Sms::create([
            'body' => 'Purchase of AED 50.00 with Debit Card ending 5501 at Side Hustle Co,',
            'meta' => ['body' => 'Purchase of AED {amount} with {card} at {brand},', 'data' => ['card' => 'Debit Card ending 5501']],
            'transaction_id' => $debit->id,
        ]);

        $account = $this->account(['name' => 'Everyday', 'numbers' => ['5501']]);

        $this->postJson("/api/v1/accounts/{$account->id}/past")->assertOk()->assertJsonPath('moved', 1);

        $this->assertSame('out', $debit->fresh()->direction);
    }

    public function test_moving_past_transactions_keeps_the_stored_direction_when_no_template_matches_it_any_more(): void
    {
        $brand = Brand::factory()->create(['category_id' => null]);
        $transaction = Transaction::factory()->create(['brand_id' => $brand->id, 'direction' => 'out', 'amount' => 75]);
        Sms::create([
            'body' => 'Something credited to account XXX5501',
            'meta' => ['body' => 'A retired template {account}, no longer in config', 'data' => ['account' => 'account XXX5501']],
            'transaction_id' => $transaction->id,
        ]);

        $account = $this->account(['name' => 'Everyday', 'numbers' => ['5501']]);

        $this->postJson("/api/v1/accounts/{$account->id}/past")->assertOk()->assertJsonPath('moved', 1);

        $this->assertSame('out', $transaction->fresh()->direction);
    }

    public function test_the_pages(): void
    {
        $this->withoutVite();
        $account = $this->account(['name' => 'Everyday']);

        $this->get('/accounts')->assertOk()->assertInertia(fn ($page) => $page->component('Account/Index'));
        $this->get("/accounts/{$account->id}")->assertOk()->assertInertia(fn ($page) => $page->component('Account/Show')->where('accountId', $account->id));
        $this->get('/accounts/999')->assertNotFound();
    }

    private function account(array $attributes, ?float $balance = null, string $on = '2026-12-01'): Account
    {
        $account = Account::factory()->create($attributes);

        if ($balance !== null) {
            BalanceCheck::create(['account_id' => $account->id, 'at' => "{$on} 23:59:59", 'balance' => $balance, 'source' => BalanceCheck::TYPED]);
        }

        return $account;
    }

    private function flow(Account $account, string $direction, float $amount, string $at, ?Brand $brand = null): Transaction
    {
        return Transaction::factory()->create([
            'account_id' => $account->id,
            'direction' => $direction,
            'amount' => $amount,
            'created_at' => $at,
            ...($brand ? ['brand_id' => $brand->id] : []),
        ]);
    }

    private function smsTransaction(array $data, ?Account $account = null): Transaction
    {
        $transaction = Transaction::factory()->create(['account_id' => $account?->id]);
        Sms::create(['body' => 'SMS ' . $transaction->id, 'meta' => ['body' => 'template', 'data' => $data], 'transaction_id' => $transaction->id]);

        return $transaction;
    }
}
