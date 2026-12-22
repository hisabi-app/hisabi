<?php

namespace Tests\Feature\Api\V1;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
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
            ->assertJsonPath('data.0.account', ['id' => $this->card->id, 'name' => 'Travel card', 'kind' => 'credit_card'])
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
            ->assertJsonPath('transaction.account', ['id' => $this->card->id, 'name' => 'Travel card', 'kind' => 'credit_card'])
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
        $this->actingAs($this->user)->postJson('/api/v1/transactions', ['amount' => 20, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-02', 'direction' => 'in'])->assertCreated();
        $this->actingAs($this->user)->postJson('/api/v1/transactions', ['amount' => 20, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-03', 'direction' => null])->assertCreated();

        $this->assertSame(['in', 'in', 'out'], Transaction::query()->orderBy('id')->pluck('direction')->all());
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

        $edit(['account_id' => $this->card->id, 'direction' => 'in'])
            ->assertOk()
            ->assertJsonPath('transaction.account.name', 'Travel card')
            ->assertJsonPath('transaction.direction', 'in')
            ->assertJsonPath('transaction.created_at', '2026-12-05');
        $this->assertSame($this->card->id, $transaction->fresh()->account_id);
        $this->assertSame('in', $transaction->fresh()->direction);

        // Not sent: the direction stays
        $edit(['account_id' => null])->assertOk()->assertJsonPath('transaction.account', null)->assertJsonPath('transaction.direction', 'in');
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
            ->assertJsonPath('transactions.0.account', ['id' => $this->card->id, 'name' => 'Travel card', 'kind' => 'credit_card'])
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
