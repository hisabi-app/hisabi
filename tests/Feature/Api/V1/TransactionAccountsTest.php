<?php

namespace Tests\Feature\Api\V1;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Every transaction on an account: the account and direction in each row, adding and editing with them, the last
 * account Add by hand remembers, moving many at once, and the account filter.
 */
class TransactionAccountsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Brand $shop;
    private Brand $employer;
    private Account $everyday;
    private Account $card;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');

        $this->user = User::factory()->create();
        $this->shop = Brand::factory()->create([
            'name' => 'Corner Shop',
            'category_id' => Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES])->id,
        ]);
        $this->employer = Brand::factory()->create([
            'name' => 'Acme',
            'category_id' => Category::factory()->create(['name' => 'Pay', 'type' => Category::INCOME])->id,
        ]);
        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]);
        $this->card = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_each_row_says_its_direction_and_account(): void
    {
        $on = Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $this->card->id, 'created_at' => '2026-12-03 10:00:00']);
        $none = Transaction::factory()->create(['brand_id' => $this->employer->id, 'direction' => Transaction::IN, 'created_at' => '2026-12-01 10:00:00']);

        $this->actingAs($this->user)
            ->getJson('/api/v1/transactions?sort=-created_at')
            ->assertOk()
            ->assertJsonPath('data.0.id', $on->id)
            ->assertJsonPath('data.0.direction', 'out')
            ->assertJsonPath('data.0.account', ['id' => $this->card->id, 'name' => 'Travel card', 'kind' => 'credit_card', 'currency' => 'AED'])
            ->assertJsonPath('data.1.id', $none->id)
            ->assertJsonPath('data.1.direction', 'in')
            ->assertJsonPath('data.1.account', null);
    }

    public function test_the_list_reads_the_accounts_once_however_many_rows(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->user)->getJson('/api/v1/transactions')->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $this->everyday->id]);
        $one = $count();

        foreach (range(1, 6) as $i) {
            Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $i % 2 ? $this->everyday->id : $this->card->id]);
        }

        $this->assertSame($one, $count());
    }

    public function test_adding_one_on_an_account_remembers_it_for_next_time_and_keeps_the_other_preferences(): void
    {
        $this->user->forceFill(['preferences' => ['dismissed' => ['budget-suggestion' => '2026-12']]])->save();

        $this->actingAs($this->user)
            ->postJson('/api/v1/transactions', [
                'amount' => 45.5,
                'brand_id' => $this->shop->id,
                'created_at' => '2026-12-19',
                'account_id' => $this->card->id,
            ])
            ->assertCreated()
            // The list's own shape
            ->assertJsonPath('transaction.created_at', '2026-12-19')
            ->assertJsonPath('transaction.direction', 'out')
            ->assertJsonPath('transaction.account', ['id' => $this->card->id, 'name' => 'Travel card', 'kind' => 'credit_card', 'currency' => 'AED'])
            ->assertJsonPath('transaction.brand.category.name', 'Groceries');

        $transaction = Transaction::sole();
        $this->assertSame($this->card->id, $transaction->account_id);
        $this->assertSame([
            'dismissed' => ['budget-suggestion' => '2026-12'],
            'last_account_id' => $this->card->id,
        ], $this->user->fresh()->preferences);
    }

    public function test_adding_one_takes_the_direction_given_or_the_brands(): void
    {
        $this->actingAs($this->user)->postJson('/api/v1/transactions', ['amount' => 9000, 'brand_id' => $this->employer->id, 'created_at' => '2026-12-01'])->assertCreated();
        // Income at an EXPENSES brand is a refund (B5): stored negative with the brand's own direction, out
        $this->actingAs($this->user)->postJson('/api/v1/transactions', ['amount' => 20, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-02', 'direction' => 'in'])->assertCreated();
        $this->actingAs($this->user)->postJson('/api/v1/transactions', ['amount' => 20, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-03', 'direction' => null])->assertCreated();

        $rows = Transaction::query()->orderBy('id')->get();
        $this->assertSame(['in', 'out', 'out'], $rows->pluck('direction')->all());
        $this->assertSame([9000.0, -20.0, 20.0], $rows->pluck('amount')->all());
        // No account given, nothing to remember
        $this->assertNull($this->user->fresh()->preferences);
    }

    public function test_adding_one_on_no_account_keeps_the_last_account(): void
    {
        $this->user->rememberLastAccount($this->card->id);

        $this->actingAs($this->user)
            ->postJson('/api/v1/transactions', ['amount' => 10, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-01', 'account_id' => null])
            ->assertCreated()
            ->assertJsonPath('transaction.account', null);

        $this->assertSame(['last_account_id' => $this->card->id], $this->user->fresh()->preferences);
    }

    public function test_adding_one_refuses_a_closed_or_missing_account_and_a_wrong_direction(): void
    {
        $closed = Account::factory()->create(['name' => 'Old', 'closed_on' => '2026-11-30']);
        $add = fn (array $extra) => $this->actingAs($this->user)->postJson('/api/v1/transactions', [
            'amount' => 10, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-01', ...$extra,
        ]);

        $add(['account_id' => $closed->id])->assertUnprocessable()->assertJsonValidationErrors(['account_id' => 'closed or no longer exists']);
        $add(['account_id' => 999])->assertUnprocessable()->assertJsonValidationErrors(['account_id']);
        $add(['direction' => 'sideways'])->assertUnprocessable()->assertJsonValidationErrors(['direction']);

        $this->assertSame(0, Transaction::count());
    }

    public function test_editing_one_leaves_the_account_unless_it_is_sent_and_null_takes_it_off(): void
    {
        $transaction = Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $this->everyday->id, 'amount' => 30]);
        $edit = fn (array $extra) => $this->actingAs($this->user)->putJson("/api/v1/transactions/{$transaction->id}", [
            'amount' => 30, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-05', ...$extra,
        ]);

        $edit([])->assertOk()->assertJsonPath('transaction.account.id', $this->everyday->id);
        $this->assertSame($this->everyday->id, $transaction->fresh()->account_id);

        // Money in at a spending brand is a refund (B5): stored negative, out, not literally "in"
        $edit(['account_id' => $this->card->id, 'direction' => 'in'])
            ->assertOk()
            ->assertJsonPath('transaction.account.name', 'Travel card')
            ->assertJsonPath('transaction.direction', 'out')
            ->assertJsonPath('transaction.amount', -30)
            ->assertJsonPath('transaction.created_at', '2026-12-05');
        $this->assertSame($this->card->id, $transaction->fresh()->account_id);
        $this->assertSame('out', $transaction->fresh()->direction);
        $this->assertSame(-30.0, $transaction->fresh()->amount);

        // Not sent: the refund stays as it is
        $edit(['account_id' => null])->assertOk()->assertJsonPath('transaction.account', null)->assertJsonPath('transaction.direction', 'out');
        $this->assertNull($transaction->fresh()->account_id);
    }

    public function test_editing_one_on_an_account_closed_since_keeps_it_but_cannot_move_another_onto_it(): void
    {
        $closed = Account::factory()->create(['name' => 'Old', 'closed_on' => '2026-11-30']);
        $old = Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $closed->id]);
        $other = Transaction::factory()->create(['brand_id' => $this->shop->id]);
        $body = ['amount' => 12, 'brand_id' => $this->shop->id, 'created_at' => '2026-11-20', 'account_id' => $closed->id];

        $this->actingAs($this->user)->putJson("/api/v1/transactions/{$old->id}", $body)->assertOk();
        $this->actingAs($this->user)->putJson("/api/v1/transactions/{$other->id}", $body)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['account_id']);

        $this->assertNull($other->fresh()->account_id);
    }

    public function test_moving_many_to_an_account_at_once(): void
    {
        $chosen = Transaction::factory()->count(3)->create(['brand_id' => $this->shop->id, 'account_id' => $this->everyday->id]);
        $other = Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $this->everyday->id]);

        $this->actingAs($this->user)
            ->putJson('/api/v1/transactions/account', ['ids' => $chosen->pluck('id')->all(), 'account_id' => $this->card->id])
            ->assertOk()
            ->assertJsonCount(3, 'transactions')
            ->assertJsonPath('transactions.0.account', ['id' => $this->card->id, 'name' => 'Travel card', 'kind' => 'credit_card', 'currency' => 'AED'])
            ->assertJsonPath('transactions.0.brand.name', 'Corner Shop');

        $this->assertSame([$this->card->id], Transaction::query()->whereIn('id', $chosen->pluck('id'))->pluck('account_id')->unique()->values()->all());
        $this->assertSame($this->everyday->id, $other->fresh()->account_id);

        // null takes them off
        $this->actingAs($this->user)
            ->putJson('/api/v1/transactions/account', ['ids' => [$chosen[0]->id], 'account_id' => null])
            ->assertOk()
            ->assertJsonPath('transactions.0.account', null);
        $this->assertNull($chosen[0]->fresh()->account_id);
    }

    public function test_moving_many_is_all_or_none(): void
    {
        $transaction = Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $this->everyday->id]);
        $closed = Account::factory()->create(['closed_on' => '2026-11-30']);
        $move = fn (array $body) => $this->actingAs($this->user)->putJson('/api/v1/transactions/account', $body);

        $move(['ids' => [$transaction->id, 999], 'account_id' => $this->card->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids' => 'no longer exist']);
        $move(['ids' => [$transaction->id], 'account_id' => $closed->id])->assertUnprocessable()->assertJsonValidationErrors(['account_id']);
        $move(['ids' => [$transaction->id], 'account_id' => 999])->assertUnprocessable()->assertJsonValidationErrors(['account_id']);
        // The account is said, even when it's none
        $move(['ids' => [$transaction->id]])->assertUnprocessable()->assertJsonValidationErrors(['account_id']);
        $move(['ids' => [], 'account_id' => $this->card->id])->assertUnprocessable()->assertJsonValidationErrors(['ids']);
        $move(['ids' => range(1, 1001), 'account_id' => $this->card->id])->assertUnprocessable()->assertJsonValidationErrors(['ids']);

        $this->assertSame($this->everyday->id, $transaction->fresh()->account_id);
        $this->putJson('/api/v1/transactions/account', ['ids' => [$transaction->id], 'account_id' => null])->assertOk();
    }

    public function test_moving_many_requires_authentication(): void
    {
        $transaction = Transaction::factory()->create(['brand_id' => $this->shop->id]);

        $this->putJson('/api/v1/transactions/account', ['ids' => [$transaction->id], 'account_id' => $this->card->id])->assertUnauthorized();
        $this->assertNull($transaction->fresh()->account_id);
    }

    public function test_the_list_filters_by_account_or_none(): void
    {
        $everyday = Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $this->everyday->id]);
        $card = Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $this->card->id]);
        $none = Transaction::factory()->create(['brand_id' => $this->shop->id]);
        $ids = fn (string $filter) => array_column($this->actingAs($this->user)->getJson("/api/v1/transactions?sort=id&filter[account_id]={$filter}")->assertOk()->json('data'), 'id');

        $this->assertSame([$everyday->id], $ids((string) $this->everyday->id));
        $this->assertSame([$card->id], $ids((string) $this->card->id));
        $this->assertSame([$none->id], $ids('none'));
        $this->assertSame([$everyday->id, $card->id], $ids("{$this->everyday->id},{$this->card->id}"));
    }

    public function test_the_home_shows_recent_transactions_with_their_accounts(): void
    {
        Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $this->card->id]);

        $this->actingAs($this->user)
            ->getJson('/api/v1/home')
            ->assertOk()
            ->assertJsonPath('data.recent.0.account.name', 'Travel card')
            ->assertJsonPath('data.recent.0.direction', 'out');
    }

    public function test_editing_keeps_a_timed_transaction_on_the_same_day_so_a_same_day_check_still_counts_it(): void
    {
        // Typed at 09:00 for today
        BalanceCheck::create(['account_id' => $this->everyday->id, 'at' => '2026-12-20 09:00:00', 'balance' => 5000, 'source' => BalanceCheck::TYPED]);
        // An SMS purchase at 14:05, on no account yet
        $transaction = Transaction::factory()->create(['brand_id' => $this->shop->id, 'amount' => 45, 'created_at' => '2026-12-20 14:05:00']);
        $this->actingAs($this->user);

        // Edit picks the account; the date field still sends the same day
        $this->putJson("/api/v1/transactions/{$transaction->id}", [
            'amount' => 45, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-20', 'account_id' => $this->everyday->id,
        ])->assertOk();

        $this->assertSame('2026-12-20 14:05:00', $transaction->fresh()->created_at->format('Y-m-d H:i:s'));
        $this->getJson("/api/v1/accounts/{$this->everyday->id}")->assertOk()->assertJsonPath('account.balance', 4955);

        // A note-only edit, still sending the same day, does the same
        $this->putJson("/api/v1/transactions/{$transaction->id}", [
            'amount' => 45, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-20', 'note' => 'Milk',
        ])->assertOk();
        $this->assertSame('2026-12-20 14:05:00', $transaction->fresh()->created_at->format('Y-m-d H:i:s'));

        // A different day still moves it (to midnight, as before)
        $this->putJson("/api/v1/transactions/{$transaction->id}", [
            'amount' => 45, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-19', 'account_id' => $this->everyday->id,
        ])->assertOk();
        $this->assertSame('2026-12-19 00:00:00', $transaction->fresh()->created_at->format('Y-m-d H:i:s'));
    }

    public function test_moving_many_off_no_account_takes_the_sms_templates_direction_not_the_migrations_guess(): void
    {
        // Before accounts existed, the migration could only guess 'out' from the brand; this SMS was a credit
        $transaction = Transaction::factory()->create(['brand_id' => $this->shop->id, 'direction' => Transaction::OUT, 'amount' => 2000, 'created_at' => '2026-12-05']);
        Sms::create([
            'body' => 'Inward Remittance of AED 2,000.00 has been credited into your account',
            'meta' => ['body' => '{brand} of AED {amount} has been credited into ', 'data' => []],
            'transaction_id' => $transaction->id,
        ]);
        BalanceCheck::create(['account_id' => $this->everyday->id, 'at' => '2026-12-01 23:59:59', 'balance' => 4000, 'source' => BalanceCheck::TYPED]);

        $this->actingAs($this->user)
            ->putJson('/api/v1/transactions/account', ['ids' => [$transaction->id], 'account_id' => $this->everyday->id])
            ->assertOk()
            ->assertJsonPath('transactions.0.direction', 'in');

        $this->assertSame('in', $transaction->fresh()->direction);
        // The check (4,000) plus the credit, not minus it
        $this->getJson("/api/v1/accounts/{$this->everyday->id}")->assertOk()->assertJsonPath('account.balance', 6000);
    }

    public function test_editing_one_off_no_account_takes_the_sms_templates_direction_too(): void
    {
        $transaction = Transaction::factory()->create(['brand_id' => $this->shop->id, 'direction' => Transaction::OUT, 'amount' => 2000, 'created_at' => '2026-12-05']);
        Sms::create([
            'body' => 'Inward Remittance of AED 2,000.00 has been credited into your account',
            'meta' => ['body' => '{brand} of AED {amount} has been credited into ', 'data' => []],
            'transaction_id' => $transaction->id,
        ]);
        BalanceCheck::create(['account_id' => $this->everyday->id, 'at' => '2026-12-01 23:59:59', 'balance' => 4000, 'source' => BalanceCheck::TYPED]);

        $this->actingAs($this->user)
            ->putJson("/api/v1/transactions/{$transaction->id}", [
                'amount' => 2000, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-05', 'account_id' => $this->everyday->id,
            ])
            ->assertOk()
            ->assertJsonPath('transaction.direction', 'in');

        $this->assertSame('in', $transaction->fresh()->direction);
        $this->getJson("/api/v1/accounts/{$this->everyday->id}")->assertOk()->assertJsonPath('account.balance', 6000);
    }

    public function test_moving_from_one_account_to_another_keeps_its_direction(): void
    {
        $transaction = Transaction::factory()->create(['brand_id' => $this->employer->id, 'direction' => Transaction::IN, 'account_id' => $this->card->id, 'amount' => 500]);
        // Its SMS would say 'out' on its own, but it's already on an account: the move leaves its direction alone
        Sms::create([
            'body' => 'Purchase of AED 500.00 with Debit Card ending 1234 at Corner Shop,',
            'meta' => ['body' => 'Purchase of AED {amount} with {card} at {brand},', 'data' => ['card' => 'Debit Card ending 1234']],
            'transaction_id' => $transaction->id,
        ]);

        $this->actingAs($this->user)
            ->putJson('/api/v1/transactions/account', ['ids' => [$transaction->id], 'account_id' => $this->everyday->id])
            ->assertOk()
            ->assertJsonPath('transactions.0.direction', 'in');

        $this->assertSame('in', $transaction->fresh()->direction);
        $this->assertSame($this->everyday->id, $transaction->fresh()->account_id);
    }

    public function test_moving_many_off_no_account_with_no_sms_keeps_its_direction(): void
    {
        $transaction = Transaction::factory()->create(['brand_id' => $this->shop->id, 'direction' => Transaction::OUT, 'amount' => 20]);

        $this->actingAs($this->user)
            ->putJson('/api/v1/transactions/account', ['ids' => [$transaction->id], 'account_id' => $this->everyday->id])
            ->assertOk()
            ->assertJsonPath('transactions.0.direction', 'out');

        $this->assertSame('out', $transaction->fresh()->direction);
    }

    public function test_income_at_a_spending_brand_is_stored_as_a_refund_that_nets_against_spending(): void
    {
        BalanceCheck::create(['account_id' => $this->everyday->id, 'at' => '2026-12-01 23:59:59', 'balance' => 1000, 'source' => BalanceCheck::TYPED]);
        Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $this->everyday->id, 'amount' => 100, 'created_at' => '2026-12-05']);
        $this->actingAs($this->user);
        $before = $this->getJson("/api/v1/accounts/{$this->everyday->id}")->assertOk()->json('account.balance');

        $this->postJson('/api/v1/transactions', [
            'amount' => 45, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-06', 'account_id' => $this->everyday->id, 'direction' => 'in',
        ])
            ->assertCreated()
            ->assertJsonPath('transaction.amount', -45)
            ->assertJsonPath('transaction.direction', 'out');

        $refund = Transaction::query()->where('amount', '<', 0)->sole();
        $this->assertSame(-45.0, $refund->amount);
        $this->assertSame('out', $refund->direction);

        // 100 spent, a 45 refund nets to 55 — not 145
        $this->assertSame(55.0, app(Ledger::class)->spending());
        // The account still rises by the refund
        $after = $this->getJson("/api/v1/accounts/{$this->everyday->id}")->assertOk()->json('account.balance');
        $this->assertSame(45.0, round($after - $before, 2));
    }

    public function test_an_expense_at_an_income_brand_is_stored_as_its_mirror(): void
    {
        $this->actingAs($this->user)->postJson('/api/v1/transactions', [
            'amount' => 9000, 'brand_id' => $this->employer->id, 'created_at' => '2026-12-01',
        ])->assertCreated();

        $this->actingAs($this->user)
            ->postJson('/api/v1/transactions', [
                'amount' => 500, 'brand_id' => $this->employer->id, 'created_at' => '2026-12-02', 'direction' => 'out',
            ])
            ->assertCreated()
            ->assertJsonPath('transaction.amount', -500)
            ->assertJsonPath('transaction.direction', 'in');

        // Income drops by what went the other way
        $this->assertSame(8500.0, app(Ledger::class)->total(Category::INCOME));
    }

    public function test_editing_a_refund_without_its_direction_leaves_it_a_refund(): void
    {
        $refund = Transaction::factory()->create(['brand_id' => $this->shop->id, 'amount' => -45, 'direction' => Transaction::OUT, 'created_at' => '2026-12-05']);

        $this->actingAs($this->user)
            ->putJson("/api/v1/transactions/{$refund->id}", ['amount' => 45, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-05'])
            ->assertOk()
            ->assertJsonPath('transaction.amount', -45)
            ->assertJsonPath('transaction.direction', 'out');

        $this->assertSame(-45.0, $refund->fresh()->amount);
        $this->assertSame('out', $refund->fresh()->direction);
    }

    public function test_editing_a_refunds_direction_turns_it_into_a_plain_expense(): void
    {
        $refund = Transaction::factory()->create(['brand_id' => $this->shop->id, 'amount' => -45, 'direction' => Transaction::OUT, 'created_at' => '2026-12-05']);

        $this->actingAs($this->user)
            ->putJson("/api/v1/transactions/{$refund->id}", [
                'amount' => 45, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-05', 'direction' => 'out',
            ])
            ->assertOk()
            ->assertJsonPath('transaction.amount', 45)
            ->assertJsonPath('transaction.direction', 'out');

        $this->assertSame(45.0, $refund->fresh()->amount);
        $this->assertSame('out', $refund->fresh()->direction);
    }

    public function test_putting_a_stored_refund_onto_an_account_in_edit_keeps_it_a_refund(): void
    {
        // B7: Edit shows a refund (stored negative, B5) as its real positive amount; writing that raw while moving
        // it off no account turned it into a plain purchase instead of keeping the refund's shape
        $refund = Transaction::factory()->create(['brand_id' => $this->shop->id, 'amount' => -45, 'direction' => Transaction::OUT, 'created_at' => '2026-12-05']);

        $this->actingAs($this->user)
            ->putJson("/api/v1/transactions/{$refund->id}", [
                'amount' => 45, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-05', 'account_id' => $this->everyday->id,
            ])
            ->assertOk()
            ->assertJsonPath('transaction.amount', -45)
            ->assertJsonPath('transaction.direction', 'out')
            ->assertJsonPath('transaction.account.name', 'Everyday');

        $this->assertSame(-45.0, $refund->fresh()->amount);
        $this->assertSame('out', $refund->fresh()->direction);
        $this->assertSame($this->everyday->id, $refund->fresh()->account_id);
    }

    public function test_moving_a_stored_refund_onto_an_account_with_its_brand_changed_to_income_turns_it(): void
    {
        // The same move (B7), but the brand changes too: the general branch (unchanged check, else shape()) must
        // still run, not be skipped the way the account-only branch used to skip it
        $refund = Transaction::factory()->create(['brand_id' => $this->shop->id, 'amount' => -45, 'direction' => Transaction::OUT, 'created_at' => '2026-12-05']);

        $this->actingAs($this->user)
            ->putJson("/api/v1/transactions/{$refund->id}", [
                'amount' => 45, 'brand_id' => $this->employer->id, 'created_at' => '2026-12-05', 'account_id' => $this->everyday->id,
            ])
            ->assertOk()
            ->assertJsonPath('transaction.amount', 45)
            ->assertJsonPath('transaction.direction', 'in');

        $this->assertSame(45.0, $refund->fresh()->amount);
        $this->assertSame('in', $refund->fresh()->direction);
    }

    public function test_a_note_only_edit_never_reshapes_an_older_refund_still_stored_the_raw_way(): void
    {
        // Before B5, a refund on a spending brand could be stored +X/in (the SMS's own direction, raw)
        $legacy = Transaction::factory()->create(['brand_id' => $this->shop->id, 'amount' => 45, 'direction' => Transaction::IN, 'created_at' => '2026-12-05']);

        $this->actingAs($this->user)
            ->putJson("/api/v1/transactions/{$legacy->id}", [
                'amount' => 45, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-05', 'note' => 'Refund',
            ])
            ->assertOk()
            ->assertJsonPath('transaction.amount', 45)
            ->assertJsonPath('transaction.direction', 'in');

        $this->assertSame(45.0, $legacy->fresh()->amount);
        $this->assertSame('in', $legacy->fresh()->direction);
        $this->assertSame('Refund', $legacy->fresh()->note);
    }

    public function test_adding_one_for_today_counts_after_a_balance_checked_earlier_today(): void
    {
        BalanceCheck::create(['account_id' => $this->everyday->id, 'at' => '2026-12-20 09:30:00', 'balance' => 300, 'source' => BalanceCheck::TYPED]);

        // Add by hand sends a time when the day is today (B6), so this counts after the 09:30 check
        $this->actingAs($this->user)
            ->postJson('/api/v1/transactions', [
                'amount' => 20, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-20 13:00:00', 'account_id' => $this->everyday->id,
            ])
            ->assertCreated();

        $this->getJson("/api/v1/accounts/{$this->everyday->id}")->assertOk()->assertJsonPath('account.balance', 280);
    }

    public function test_the_navigation_says_the_last_account_while_it_is_open(): void
    {
        $nav = fn () => $this->actingAs($this->user->fresh())->get('/budgets')->assertOk();

        $nav()->assertInertia(fn (AssertableInertia $page) => $page->where('nav.last_account_id', null));

        $this->user->rememberLastAccount($this->card->id);
        $nav()->assertInertia(fn (AssertableInertia $page) => $page->where('nav.last_account_id', $this->card->id));

        $this->card->update(['closed_on' => '2026-12-10']);
        $nav()->assertInertia(fn (AssertableInertia $page) => $page->where('nav.last_account_id', null));

        $this->user->fresh()->rememberLastAccount($this->everyday->id);
        $this->everyday->delete();
        $nav()->assertInertia(fn (AssertableInertia $page) => $page->where('nav.last_account_id', null));
    }
}
