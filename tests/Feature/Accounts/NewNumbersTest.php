<?php

namespace Tests\Feature\Accounts;

use App\Domains\Account\Models\Account;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Needs you once accounts exist: the card and account numbers SMS name that no account has, and the transactions on no
 * account. Choosing an account for a number adds it and moves its transactions. Every number here is invented.
 */
class NewNumbersTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Brand $shop;
    private Brand $bakery;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');

        $this->user = User::factory()->create();
        $groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $this->shop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $groceries->id]);
        $this->bakery = Brand::factory()->create(['name' => 'Green Bakery', 'category_id' => $groceries->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_with_no_open_account_neither_shows(): void
    {
        $this->fromSms(['card' => 'Debit Card ending 4821'], '2026-12-03 10:00:00');
        Transaction::factory()->create(['brand_id' => $this->shop->id]);
        // A closed one alone doesn't count
        Account::factory()->create(['name' => 'Old', 'closed_on' => '2026-11-01']);

        $this->home()
            ->assertJsonPath('data.needs_you.new_numbers', ['count' => 0, 'items' => []])
            ->assertJsonPath('data.needs_you.no_account', 0);
    }

    public function test_numbers_no_account_has_most_recent_first_with_their_latest_transaction(): void
    {
        Account::factory()->create(['name' => 'Everyday', 'numbers' => ['1290']]);
        Account::factory()->create(['name' => 'Old card', 'numbers' => ['7070'], 'closed_on' => '2026-06-01']);

        $this->fromSms(['card' => 'Debit Card ending 4821'], '2026-12-01 10:00:00', $this->shop);
        $this->fromSms(['card' => 'XXXX4821'], '2026-12-03 18:00:00', $this->bakery);
        $this->fromSms(['account' => 'A/C XXX3355'], '2026-12-05 09:00:00', $this->shop);
        // The account's number wins over the card's: this one is 3355's, whose latest it isn't
        $this->fromSms(['account' => 'A/C XXX3355', 'card' => 'Debit Card ending 4821'], '2026-11-02 09:00:00', $this->shop);
        // An account has these numbers (a closed one is still found by its numbers), so they aren't new
        $this->fromSms(['card' => 'Debit Card ending 1290'], '2026-12-10 10:00:00');
        $this->fromSms(['card' => 'Debit Card ending 7070'], '2026-12-11 10:00:00');
        // No number long enough to be one
        $this->fromSms(['card' => 'Card 12'], '2026-12-12 10:00:00');
        // On an account already
        $this->fromSms(['card' => 'Debit Card ending 9999'], '2026-12-13 10:00:00', $this->shop, Account::factory()->create()->id);

        $this->home()->assertJsonPath('data.needs_you.new_numbers', [
            'count' => 2,
            'items' => [
                ['number' => '3355', 'transactions' => 2, 'brand' => 'Corner Shop', 'created_at' => '2026-12-05'],
                ['number' => '4821', 'transactions' => 2, 'brand' => 'Green Bakery', 'created_at' => '2026-12-03'],
            ],
        ]);
    }

    public function test_transactions_on_no_account_are_counted_once_an_account_is_open(): void
    {
        $account = Account::factory()->create(['name' => 'Everyday']);
        Transaction::factory()->count(3)->create(['brand_id' => $this->shop->id]);
        Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $account->id]);
        // A transfer leg is never "without an account" this way
        Transaction::factory()->create(['brand_id' => null, 'kind' => Transaction::TRANSFER]);

        $this->home()->assertJsonPath('data.needs_you.no_account', 3);
    }

    public function test_the_numbers_take_the_same_few_queries_however_many_transactions(): void
    {
        Account::factory()->create(['name' => 'Everyday', 'numbers' => ['1290']]);
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->home();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $this->fromSms(['card' => 'Debit Card ending 4821'], '2026-12-01 10:00:00');
        $this->fromSms(['account' => 'A/C XXX3355'], '2026-12-02 10:00:00');
        $few = $queries();

        foreach (range(3, 18) as $day) {
            $this->fromSms(['card' => $day % 2 ? 'Debit Card ending 4821' : 'XXXX5566'], sprintf('2026-12-%02d 10:00:00', $day), $day % 3 ? $this->shop : $this->bakery);
            Transaction::factory()->create(['brand_id' => $this->shop->id]);
        }

        $this->assertSame($few, $queries());
    }

    public function test_choosing_an_account_for_a_number_adds_it_and_moves_its_transactions_in_their_templates_direction(): void
    {
        $everyday = Account::factory()->create(['name' => 'Everyday', 'numbers' => ['1290']]);
        $other = Account::factory()->create(['name' => 'Other', 'numbers' => ['9076']]);

        $purchase = $this->fromSms(['card' => 'Debit Card ending 4821'], '2026-12-01 10:00:00', $this->shop);
        // Its brand's guess was out, but its template is a credit
        $refund = $this->fromSms(['account' => 'account no. XXX4821'], '2026-12-02 10:00:00', $this->shop, null, '{brand} of AED {amount} has been credited to your {account} on {date} {time}.');
        // On another account already: left alone
        $elsewhere = $this->fromSms(['card' => 'Debit Card ending 4821'], '2026-12-03 10:00:00', $this->shop, $other->id);
        // Another number of the account's: not this one's to move
        $own = $this->fromSms(['card' => 'Debit Card ending 1290'], '2026-12-04 10:00:00', $this->shop);
        $unrelated = $this->fromSms(['card' => 'Debit Card ending 5566'], '2026-12-05 10:00:00', $this->shop);

        $this->actingAs($this->user)
            ->postJson("/api/v1/accounts/{$everyday->id}/numbers", ['number' => '4821'])
            ->assertOk()
            ->assertJsonPath('moved', 2)
            ->assertJsonPath('account.id', $everyday->id)
            ->assertJsonPath('account.numbers', ['1290', '4821']);

        $this->assertSame($everyday->id, $purchase->fresh()->account_id);
        $this->assertSame('out', $purchase->fresh()->direction);
        $this->assertSame($everyday->id, $refund->fresh()->account_id);
        $this->assertSame('in', $refund->fresh()->direction);
        $this->assertSame($other->id, $elsewhere->fresh()->account_id);
        $this->assertNull($own->fresh()->account_id);
        $this->assertNull($unrelated->fresh()->account_id);

        // Not new any more; 1290's transaction is on no account, but its number has one
        $this->home()
            ->assertJsonPath('data.needs_you.new_numbers.count', 1)
            ->assertJsonPath('data.needs_you.new_numbers.items.0.number', '5566')
            ->assertJsonPath('data.needs_you.no_account', 2);
    }

    public function test_a_number_is_digits_and_on_one_account_only(): void
    {
        $everyday = Account::factory()->create(['name' => 'Everyday', 'numbers' => ['1290']]);
        Account::factory()->create(['name' => 'Other', 'numbers' => ['9076']]);
        $add = fn (array $body, ?int $id = null) => $this->actingAs($this->user)->postJson('/api/v1/accounts/' . ($id ?? $everyday->id) . '/numbers', $body);

        $add(['number' => '9076'])->assertUnprocessable()->assertJsonValidationErrors(['number' => '9076 is already on Other.']);
        $add(['number' => '12'])->assertUnprocessable()->assertJsonValidationErrors(['number']);
        $add(['number' => '1234567'])->assertUnprocessable()->assertJsonValidationErrors(['number']);
        $add(['number' => 'abcd'])->assertUnprocessable()->assertJsonValidationErrors(['number']);
        $add([])->assertUnprocessable()->assertJsonValidationErrors(['number']);
        $add(['number' => '4821'], 999)->assertNotFound();

        $this->assertSame(['1290'], $everyday->fresh()->numbers);

        // Its own number again changes nothing
        $add(['number' => '1290'])->assertOk()->assertJsonPath('moved', 0)->assertJsonPath('account.numbers', ['1290']);
    }

    public function test_adding_a_number_requires_authentication(): void
    {
        $everyday = Account::factory()->create(['name' => 'Everyday']);

        $this->postJson("/api/v1/accounts/{$everyday->id}/numbers", ['number' => '4821'])->assertUnauthorized();
        $this->assertSame([], $everyday->fresh()->numbers);
    }

    private function home()
    {
        return $this->actingAs($this->user)->getJson('/api/v1/home')->assertOk();
    }

    /**
     * A transaction read from an SMS whose parsed data is $data.
     */
    private function fromSms(array $data, string $at, ?Brand $brand = null, ?int $accountId = null, string $template = 'Purchase of AED {amount} with {card} at {brand},'): Transaction
    {
        $transaction = Transaction::factory()->create([
            'brand_id' => ($brand ?? $this->shop)->id,
            'account_id' => $accountId,
            'amount' => 25,
            'created_at' => $at,
        ]);
        Sms::create(['body' => 'SMS ' . $transaction->id, 'meta' => ['body' => $template, 'data' => $data], 'transaction_id' => $transaction->id]);

        return $transaction;
    }
}
