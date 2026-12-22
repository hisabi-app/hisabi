<?php

namespace Tests\Feature\Transfers;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use App\Domains\Transfer\Models\TransferDismissal;
use App\Domains\Transfer\Services\TransferMatcher;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Needs you's "Looks like a transfer" (suggested pairs) and "Where did it go?" (legs still waiting). Invented data.
 */
class TransferNeedsYouTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Account $everyday;
    private Account $savings;
    private Account $card;
    private Brand $shop;
    private Brand $salary;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');

        $this->user = User::factory()->create();
        $this->everyday = Account::factory()->create(['name' => 'Everyday']);
        $this->savings = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS]);
        $this->card = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD]);
        $this->shop = Brand::factory()->create(['category_id' => Category::factory()->create(['type' => Category::EXPENSES])->id]);
        $this->salary = Brand::factory()->create(['category_id' => Category::factory()->create(['type' => Category::INCOME])->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_money_out_and_the_same_money_in_elsewhere_within_four_days_is_suggested(): void
    {
        $out = $this->standard($this->shop, $this->everyday, Transaction::OUT, 750, '2026-12-15 10:00:00');
        $in = $this->leg($this->savings, Transaction::IN, 750, '2026-12-17 09:00:00');

        $this->actingAs($this->user)->getJson('/api/v1/home')
            ->assertJsonPath('data.needs_you.transfers.count', 1)
            ->assertJsonPath('data.needs_you.transfers.items.0.out.id', $out->id)
            ->assertJsonPath('data.needs_you.transfers.items.0.out.brand.id', $this->shop->id)
            ->assertJsonPath('data.needs_you.transfers.items.0.out.account.id', $this->everyday->id)
            ->assertJsonPath('data.needs_you.transfers.items.0.in.id', $in->id)
            ->assertJsonPath('data.needs_you.transfers.items.0.in.transfer.waiting', true)
            ->assertJsonPath('data.needs_you.waiting_legs.count', 0);
    }

    public function test_what_is_never_suggested(): void
    {
        // On the same account
        $this->standard($this->shop, $this->everyday, Transaction::OUT, 100, '2026-12-15 10:00:00');
        $this->standard($this->salary, $this->everyday, Transaction::IN, 100, '2026-12-15 11:00:00');
        // Another amount
        $this->standard($this->shop, $this->everyday, Transaction::OUT, 110, '2026-12-15 10:00:00');
        $this->standard($this->salary, $this->savings, Transaction::IN, 111, '2026-12-15 11:00:00');
        // More than four days apart
        $this->standard($this->shop, $this->everyday, Transaction::OUT, 120, '2026-12-10 23:00:00');
        $this->standard($this->salary, $this->savings, Transaction::IN, 120, '2026-12-15 00:00:00');
        // Money out both times
        $this->standard($this->shop, $this->everyday, Transaction::OUT, 130, '2026-12-15 10:00:00');
        $this->standard($this->shop, $this->savings, Transaction::OUT, 130, '2026-12-15 11:00:00');
        // One on no account
        $this->standard($this->shop, $this->everyday, Transaction::OUT, 140, '2026-12-15 10:00:00');
        $this->standard($this->salary, null, Transaction::IN, 140, '2026-12-15 11:00:00');

        // Two waiting legs are linked or asked about as legs, never suggested
        $this->leg($this->everyday, Transaction::OUT, 200, '2026-12-15 10:00:00');
        $this->leg($this->savings, Transaction::IN, 200, '2026-12-15 10:00:00');

        // Older than 60 days
        $this->standard($this->shop, $this->everyday, Transaction::OUT, 300, '2026-10-01 10:00:00');
        $this->standard($this->salary, $this->savings, Transaction::IN, 300, '2026-10-01 11:00:00');

        // A leg already on a transfer
        $linked = $this->leg($this->savings, Transaction::IN, 400, '2026-12-15 10:00:00');
        Transfer::query()->create(['in_transaction_id' => $linked->id]);
        $this->standard($this->shop, $this->everyday, Transaction::OUT, 400, '2026-12-15 10:00:00');

        // Dismissed
        $out = $this->standard($this->shop, $this->everyday, Transaction::OUT, 500, '2026-12-15 10:00:00');
        $in = $this->standard($this->salary, $this->card, Transaction::IN, 500, '2026-12-16 09:00:00');
        TransferDismissal::query()->create(['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id]);

        $this->assertSame(['count' => 0, 'items' => []], app(TransferMatcher::class)->suggestions());
    }

    public function test_a_refund_stored_negative_counts_as_the_money_in_it_was(): void
    {
        $out = $this->leg($this->everyday, Transaction::OUT, 60, '2026-12-15 10:00:00');
        // Money back at a spending brand: stored negative, money out (Transaction::shape())
        $refund = $this->standard($this->shop, $this->card, Transaction::OUT, -60, '2026-12-16 10:00:00');

        $suggestions = app(TransferMatcher::class)->suggestions();

        $this->assertSame([[$out->id, $refund->id]], array_map(fn (array $pair) => [$pair['out']->id, $pair['in']->id], $suggestions['items']));
    }

    public function test_pairs_are_taken_one_to_one_the_closest_days_first(): void
    {
        $outEarly = $this->standard($this->shop, $this->everyday, Transaction::OUT, 500, '2026-12-10 10:00:00');
        $outLate = $this->standard($this->shop, $this->card, Transaction::OUT, 500, '2026-12-13 10:00:00');
        $in = $this->standard($this->salary, $this->savings, Transaction::IN, 500, '2026-12-13 12:00:00');
        $inLater = $this->standard($this->salary, $this->savings, Transaction::IN, 500, '2026-12-14 09:00:00');

        $suggestions = app(TransferMatcher::class)->suggestions();

        $this->assertSame(2, $suggestions['count']);
        $pairs = array_map(fn (array $pair) => [$pair['out']->id, $pair['in']->id], $suggestions['items']);
        $this->assertEqualsCanonicalizing([[$outLate->id, $in->id], [$outEarly->id, $inLater->id]], $pairs);
    }

    public function test_a_dismissed_pair_leaves_needs_you(): void
    {
        $out = $this->standard($this->shop, $this->everyday, Transaction::OUT, 750, '2026-12-15 10:00:00');
        $in = $this->standard($this->salary, $this->savings, Transaction::IN, 750, '2026-12-15 11:00:00');

        $this->actingAs($this->user)->postJson('/api/v1/transfers/dismiss', ['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id])->assertNoContent();

        $this->actingAs($this->user)->getJson('/api/v1/home')->assertJsonPath('data.needs_you.transfers.count', 0);
    }

    public function test_needs_you_lists_ten_and_counts_them_all(): void
    {
        foreach (range(1, 12) as $i) {
            $this->standard($this->shop, $this->everyday, Transaction::OUT, 100 + $i, '2026-12-10 10:00:00');
            $this->standard($this->salary, $this->savings, Transaction::IN, 100 + $i, '2026-12-11 10:00:00');
        }

        $this->actingAs($this->user)->getJson('/api/v1/home')
            ->assertJsonPath('data.needs_you.transfers.count', 12)
            ->assertJsonCount(10, 'data.needs_you.transfers.items');
    }

    public function test_a_leg_waiting_more_than_four_days_asks_where_it_went(): void
    {
        $old = $this->leg($this->everyday, Transaction::OUT, 2000, '2026-12-15 23:00:00');
        $older = $this->leg($this->savings, Transaction::IN, 90, '2026-12-01 08:00:00');
        // Four days or less, still within reach of its other side
        $this->leg($this->everyday, Transaction::OUT, 30, '2026-12-16 00:00:00');
        // Settled ones aren't waiting
        $settled = $this->leg($this->everyday, Transaction::OUT, 70, '2026-12-01 08:00:00');
        Transfer::query()->create(['out_transaction_id' => $settled->id]);

        $this->actingAs($this->user)->getJson('/api/v1/home')
            ->assertJsonPath('data.needs_you.waiting_legs.count', 2)
            ->assertJsonPath('data.needs_you.waiting_legs.items.0.id', $old->id)
            ->assertJsonPath('data.needs_you.waiting_legs.items.0.transfer.waiting', true)
            ->assertJsonPath('data.needs_you.waiting_legs.items.0.transfer.from.name', 'Everyday')
            ->assertJsonPath('data.needs_you.waiting_legs.items.1.id', $older->id);
    }

    public function test_without_an_open_account_there_is_nothing_to_ask(): void
    {
        Account::query()->update(['closed_on' => '2026-11-30']);
        $this->leg($this->everyday, Transaction::OUT, 2000, '2026-12-01 10:00:00');

        $this->actingAs($this->user)->getJson('/api/v1/home')
            ->assertJsonPath('data.needs_you.transfers', ['count' => 0, 'items' => []])
            ->assertJsonPath('data.needs_you.waiting_legs', ['count' => 0, 'items' => []]);
    }

    /**
     * B3: "CREDIT CARD PAYMENT for 4xxxxxxxxxxx5521 via MOBAPP of AED 1,200.00 was debited from 03/05/2026 09:15."
     * names no account it left from, so the out leg is made with none; its destination (the card number, 5521,
     * invented) is Travel card, linked as the in leg. It's already a linked leg, not a waiting one, so no_account
     * must count it (once, not alongside waiting_legs); choosing From in the sheet fixes it.
     */
    public function test_a_pasted_card_payment_leaves_its_paying_leg_on_no_account_until_chosen(): void
    {
        BalanceCheck::query()->create([
            'account_id' => $this->card->id,
            'at' => '2026-04-30 23:59:59',
            'balance' => 2900,
            'source' => BalanceCheck::TYPED,
        ]);
        $out = Transaction::query()->create([
            'amount' => 1200,
            'account_id' => null,
            'direction' => Transaction::OUT,
            'kind' => Transaction::TRANSFER,
            'created_at' => '2026-05-03 09:15:00',
        ]);
        $in = $this->leg($this->card, Transaction::IN, 1200, '2026-05-03 09:15:00');
        $transfer = Transfer::query()->create(['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id]);

        $this->actingAs($this->user)->getJson('/api/v1/home')
            ->assertJsonPath('data.needs_you.no_account', 1)
            ->assertJsonPath('data.needs_you.waiting_legs.count', 0);

        $this->actingAs($this->user)->putJson("/api/v1/transfers/{$transfer->id}", [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => $this->card->id,
            'amount' => 1200,
            'created_at' => '2026-05-03',
        ])->assertOk();

        $this->assertSame($this->everyday->id, $out->fresh()->account_id);

        $this->actingAs($this->user)->getJson('/api/v1/home')->assertJsonPath('data.needs_you.no_account', 0);

        $accounts = collect($this->actingAs($this->user)->getJson('/api/v1/accounts')->json('groups'))
            ->flatMap(fn (array $group) => $group['accounts']);

        // json_decode drops the trailing zero of a whole float, so compare as numbers
        $this->assertEquals(-1200.0, $accounts->firstWhere('id', $this->everyday->id)['shown']);
        $this->assertEquals(1700.0, $accounts->firstWhere('id', $this->card->id)['shown']);
    }

    private function leg(Account $account, string $direction, float $amount, string $at): Transaction
    {
        return Transaction::query()->create([
            'amount' => $amount,
            'account_id' => $account->id,
            'direction' => $direction,
            'kind' => Transaction::TRANSFER,
            'created_at' => $at,
        ]);
    }

    private function standard(Brand $brand, ?Account $account, string $direction, float $amount, string $at): Transaction
    {
        return Transaction::query()->create([
            'amount' => $amount,
            'brand_id' => $brand->id,
            'account_id' => $account?->id,
            'direction' => $direction,
            'created_at' => $at,
        ]);
    }
}
