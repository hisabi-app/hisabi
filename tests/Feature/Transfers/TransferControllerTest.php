<?php

namespace Tests\Feature\Transfers;

use App\Domains\Account\Models\Account;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use App\Domains\Transfer\Models\TransferDismissal;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Transfers by hand: made, changed, deleted, linked from two transactions, unlinked, dismissed and settled.
 * Invented accounts and amounts.
 */
class TransferControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Account $everyday;
    private Account $savings;
    private Account $card;
    private Brand $shop;
    private Brand $employer;
    private Brand $savingsBrand;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');

        $this->user = User::factory()->create();
        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]);
        $this->savings = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS]);
        $this->card = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD]);
        $this->shop = Brand::factory()->create([
            'name' => 'Corner Shop',
            'category_id' => Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES])->id,
        ]);
        $this->employer = Brand::factory()->create([
            'name' => 'Acme',
            'category_id' => Category::factory()->create(['name' => 'Pay', 'type' => Category::INCOME])->id,
        ]);
        $this->savingsBrand = Brand::factory()->create([
            'name' => 'Car Fund',
            'category_id' => Category::factory()->create(['name' => 'Saving', 'type' => Category::SAVINGS])->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_transfer_is_two_legs_linked(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/v1/transfers', [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => $this->card->id,
            'amount' => 2900,
            'created_at' => '2026-12-20',
            'time' => '09:41:05',
            'note' => 'December bill',
        ])->assertCreated();

        $transfer = Transfer::sole();
        [$out, $in] = [Transaction::query()->findOrFail($transfer->out_transaction_id), Transaction::query()->findOrFail($transfer->in_transaction_id)];

        foreach ([[$out, $this->everyday, Transaction::OUT], [$in, $this->card, Transaction::IN]] as [$leg, $account, $direction]) {
            $this->assertSame(Transaction::TRANSFER, $leg->kind);
            $this->assertNull($leg->brand_id);
            $this->assertSame($direction, $leg->direction);
            $this->assertSame(2900.0, $leg->amount);
            $this->assertSame($account->id, $leg->account_id);
            $this->assertSame('2026-12-20 09:41:05', $leg->created_at->format('Y-m-d H:i:s'));
            $this->assertSame('December bill', $leg->note);
        }

        $response->assertJsonPath('transactions.0.id', $out->id)
            ->assertJsonPath('transactions.1.id', $in->id)
            ->assertJsonPath('transactions.0.brand', ['id' => null, 'name' => 'Transfer', 'category' => null])
            ->assertJsonPath('transactions.0.transfer', [
                'id' => $transfer->id,
                'label' => 'Card payment',
                'from' => ['id' => $this->everyday->id, 'name' => 'Everyday', 'kind' => Account::CURRENT, 'currency' => 'AED'],
                'to' => ['id' => $this->card->id, 'name' => 'Travel card', 'kind' => Account::CREDIT_CARD, 'currency' => 'AED'],
                'out_transaction_id' => $out->id,
                'in_transaction_id' => $in->id,
                'amount' => 2900,
                'received_amount' => 2900,
                'waiting' => false,
                'untracked' => false,
            ])
            ->assertJsonPath('transactions.1.transfer.id', $transfer->id)
            ->assertJsonPath('transactions.1.account.id', $this->card->id);
    }

    public function test_a_transfer_without_a_time_sits_at_the_start_of_its_day_and_in_one_currency_receives_what_left(): void
    {
        // In one currency, what arrived is what left
        $this->actingAs($this->user)->postJson('/api/v1/transfers', [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => $this->savings->id,
            'amount' => 500,
            'received_amount' => 498.5,
            'created_at' => '2026-12-18',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['received_amount' => 'Everyday and Rainy day are both in AED, so what arrived is what left.']);
        $this->assertSame(0, Transfer::count());

        $this->actingAs($this->user)->postJson('/api/v1/transfers', [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => $this->savings->id,
            'amount' => 500,
            'received_amount' => 500,
            'created_at' => '2026-12-18',
        ])->assertCreated()
            ->assertJsonPath('transactions.0.transfer.label', 'Transfer')
            ->assertJsonPath('transactions.0.transfer.amount', 500)
            ->assertJsonPath('transactions.0.transfer.received_amount', 500);

        $in = Transfer::sole()->inTransaction;
        $this->assertSame(500.0, $in->amount);
        $this->assertSame('2026-12-18 00:00:00', $in->created_at->format('Y-m-d H:i:s'));
    }

    public function test_a_transfer_needs_two_different_open_accounts_and_an_amount(): void
    {
        $closed = Account::factory()->create(['closed_on' => '2026-11-30']);

        $this->actingAs($this->user)->postJson('/api/v1/transfers', [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => $this->everyday->id,
            'amount' => 0,
            'created_at' => '20-12-2026',
        ])->assertUnprocessable()->assertJsonValidationErrors(['to_account_id', 'amount', 'created_at']);

        $this->actingAs($this->user)->postJson('/api/v1/transfers', [
            'from_account_id' => $closed->id,
            'to_account_id' => $this->everyday->id,
            'amount' => 10,
            'created_at' => '2026-12-20',
        ])->assertUnprocessable()->assertJsonValidationErrors(['from_account_id']);

        $this->assertSame(0, Transaction::count());
    }

    public function test_changing_a_transfer_moves_its_legs_and_changes_both(): void
    {
        $transfer = $this->transfer($this->everyday, $this->savings, 300, '2026-12-10 08:15:00');

        $this->actingAs($this->user)->putJson("/api/v1/transfers/{$transfer->id}", [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => $this->card->id,
            'amount' => 350,
            'created_at' => '2026-12-10',
            'note' => 'Paid the card instead',
        ])->assertOk()
            ->assertJsonPath('transactions.0.transfer.to.id', $this->card->id)
            ->assertJsonPath('transactions.0.transfer.label', 'Card payment');

        $transfer->refresh();
        $this->assertSame($this->card->id, $transfer->inTransaction->account_id);
        $this->assertSame([350.0, 350.0], [$transfer->outTransaction->amount, $transfer->inTransaction->amount]);
        // The same day keeps the time it had
        $this->assertSame('2026-12-10 08:15:00', $transfer->outTransaction->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('Paid the card instead', $transfer->inTransaction->note);

        $this->actingAs($this->user)->putJson("/api/v1/transfers/{$transfer->id}", [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => $this->card->id,
            'amount' => 350,
            'created_at' => '2026-12-12',
            'time' => '17:00:00',
        ])->assertOk();

        $transfer->refresh();
        $this->assertSame('2026-12-12 17:00:00', $transfer->inTransaction->created_at->format('Y-m-d H:i:s'));
        // A note not sent stays
        $this->assertSame('Paid the card instead', $transfer->outTransaction->note);
    }

    public function test_changing_a_transfer_refuses_an_empty_side_it_tracks(): void
    {
        $transfer = $this->transfer($this->everyday, $this->savings, 300, '2026-12-10 08:15:00');

        $this->actingAs($this->user)->putJson("/api/v1/transfers/{$transfer->id}", [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => null,
            'amount' => 300,
            'created_at' => '2026-12-10',
        ])->assertUnprocessable()->assertJsonPath('errors.to_account_id.0', 'Pick the account it went to.');

        $this->actingAs($this->user)->putJson("/api/v1/transfers/{$transfer->id}", [
            'from_account_id' => $this->savings->id,
            'to_account_id' => $this->savings->id,
            'amount' => 300,
            'created_at' => '2026-12-10',
        ])->assertUnprocessable()->assertJsonValidationErrors(['to_account_id']);

        $this->assertSame($this->savings->id, $transfer->inTransaction->fresh()->account_id);
    }

    public function test_a_one_sided_transfer_keeps_its_untracked_side_or_gets_it_made(): void
    {
        $leg = $this->leg($this->everyday, Transaction::OUT, 800, '2026-12-01 12:00:00');
        $transfer = Transfer::query()->create(['out_transaction_id' => $leg->id]);

        $this->actingAs($this->user)->putJson("/api/v1/transfers/{$transfer->id}", [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => null,
            'amount' => 820,
            'created_at' => '2026-12-01',
        ])->assertOk()
            ->assertJsonCount(1, 'transactions')
            ->assertJsonPath('transactions.0.transfer.untracked', true)
            ->assertJsonPath('transactions.0.transfer.to', null)
            ->assertJsonPath('transactions.0.amount', 820);

        $this->actingAs($this->user)->putJson("/api/v1/transfers/{$transfer->id}", [
            'from_account_id' => $this->everyday->id,
            'to_account_id' => $this->savings->id,
            'amount' => 820,
            'created_at' => '2026-12-01',
        ])->assertOk()->assertJsonCount(2, 'transactions');

        $in = $transfer->fresh()->inTransaction;
        $this->assertSame($this->savings->id, $in->account_id);
        $this->assertSame('2026-12-01 12:00:00', $in->created_at->format('Y-m-d H:i:s'));
    }

    public function test_deleting_a_transfer_removes_both_legs(): void
    {
        $transfer = $this->transfer($this->everyday, $this->savings, 300, '2026-12-10 08:15:00');
        $ids = [$transfer->out_transaction_id, $transfer->in_transaction_id];

        $this->actingAs($this->user)->deleteJson("/api/v1/transfers/{$transfer->id}")
            ->assertOk()
            ->assertExactJson(['deleted' => $ids]);

        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, Transfer::count());
    }

    public function test_deleting_one_leg_leaves_the_other_one_sided_and_then_none(): void
    {
        $transfer = $this->transfer($this->everyday, $this->savings, 300, '2026-12-10 08:15:00');

        $this->actingAs($this->user)->deleteJson("/api/v1/transactions/{$transfer->in_transaction_id}")->assertOk();

        $transfer->refresh();
        $this->assertNull($transfer->in_transaction_id);
        $this->assertNotNull($transfer->out_transaction_id);

        $this->actingAs($this->user)->getJson('/api/v1/transactions')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.transfer.untracked', true);

        $this->actingAs($this->user)->deleteJson("/api/v1/transactions/{$transfer->out_transaction_id}")->assertOk();

        $this->assertSame(0, Transfer::count());
    }

    public function test_two_transactions_are_linked_keeping_their_brands_and_unlinked_getting_them_back(): void
    {
        $out = $this->standard($this->savingsBrand, $this->everyday, Transaction::OUT, 750, '2026-12-18 10:05:00');
        $in = $this->standard($this->employer, $this->savings, Transaction::IN, 750, '2026-12-18 10:06:00');

        $this->actingAs($this->user)->postJson('/api/v1/transfers/link', [
            'out_transaction_id' => $out->id,
            'in_transaction_id' => $in->id,
        ])->assertOk()
            ->assertJsonPath('transactions.0.id', $out->id)
            ->assertJsonPath('transactions.0.transfer.from.id', $this->everyday->id)
            ->assertJsonPath('transactions.1.transfer.to.id', $this->savings->id);

        $transfer = Transfer::sole();
        $this->assertSame([$this->savingsBrand->id, $this->employer->id], [$transfer->out_brand_id, $transfer->in_brand_id]);
        $this->assertSame([Transaction::TRANSFER, null], [$out->fresh()->kind, $out->fresh()->brand_id]);

        $this->actingAs($this->user)->postJson("/api/v1/transfers/{$transfer->id}/unlink")
            ->assertOk()
            ->assertJsonPath('transactions.0.brand.name', 'Car Fund')
            ->assertJsonPath('transactions.0.transfer', null)
            ->assertJsonPath('transactions.1.brand.name', 'Acme');

        $this->assertSame([Transaction::STANDARD, $this->savingsBrand->id, Transaction::OUT, 750.0], [$out->fresh()->kind, $out->fresh()->brand_id, $out->fresh()->direction, $out->fresh()->amount]);
        $this->assertSame([Transaction::STANDARD, $this->employer->id, Transaction::IN], [$in->fresh()->kind, $in->fresh()->brand_id, $in->fresh()->direction]);
        $this->assertSame(0, Transfer::count());
        // Unlinked, it isn't suggested right back
        $this->assertTrue(TransferDismissal::query()->where(['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id])->exists());
    }

    public function test_a_refund_linked_as_money_in_is_a_positive_leg_and_comes_back_a_refund(): void
    {
        // A refund at a spending brand is stored negative, money out
        $refund = $this->standard($this->shop, $this->card, Transaction::OUT, -60, '2026-12-18 10:00:00');
        $out = $this->leg($this->everyday, Transaction::OUT, 60, '2026-12-17 09:00:00');

        $transfer = app(\App\Domains\Transfer\Services\TransferService::class)->link($out->id, $refund->id);

        $this->assertSame([60.0, Transaction::IN], [$refund->fresh()->amount, $refund->fresh()->direction]);

        app(\App\Domains\Transfer\Services\TransferService::class)->unlink($transfer->id);

        $this->assertSame([-60.0, Transaction::OUT, $this->shop->id], [$refund->fresh()->amount, $refund->fresh()->direction, $refund->fresh()->brand_id]);
        // A leg that had no brand is a transaction without one
        $this->assertSame([Transaction::STANDARD, null], [$out->fresh()->kind, $out->fresh()->brand_id]);
    }

    public function test_linking_refuses_what_cannot_be_a_transfer(): void
    {
        $out = $this->standard($this->shop, $this->everyday, Transaction::OUT, 40, '2026-12-18 10:00:00');
        $sameAccount = $this->standard($this->employer, $this->everyday, Transaction::IN, 40, '2026-12-18 11:00:00');
        $noAccount = $this->standard($this->employer, null, Transaction::IN, 40, '2026-12-18 11:00:00');
        $alsoOut = $this->standard($this->shop, $this->savings, Transaction::OUT, 40, '2026-12-18 11:00:00');

        $link = fn (Transaction $in) => $this->actingAs($this->user)->postJson('/api/v1/transfers/link', ['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id]);

        $link($sameAccount)->assertUnprocessable()->assertJsonValidationErrors(['in_transaction_id']);
        $link($noAccount)->assertUnprocessable()->assertJsonValidationErrors(['in_transaction_id']);
        $link($alsoOut)->assertUnprocessable()->assertJsonValidationErrors(['in_transaction_id']);
        $link($out)->assertUnprocessable()->assertJsonValidationErrors(['in_transaction_id']);

        $this->assertSame(0, Transfer::count());
        $this->assertSame(Transaction::STANDARD, $out->fresh()->kind);
    }

    public function test_dismissing_a_pair_remembers_it(): void
    {
        $out = $this->standard($this->shop, $this->everyday, Transaction::OUT, 40, '2026-12-18 10:00:00');
        $in = $this->standard($this->employer, $this->savings, Transaction::IN, 40, '2026-12-18 11:00:00');

        $this->actingAs($this->user)->postJson('/api/v1/transfers/dismiss', ['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id])->assertNoContent();
        $this->actingAs($this->user)->postJson('/api/v1/transfers/dismiss', ['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id])->assertNoContent();

        $this->assertSame(1, TransferDismissal::count());
    }

    public function test_settling_on_an_account_links_the_leg_waiting_there(): void
    {
        $leg = $this->leg($this->everyday, Transaction::OUT, 2000, '2026-12-01 10:00:00');
        $waiting = $this->leg($this->savings, Transaction::IN, 2000, '2026-11-29 09:00:00');

        $this->actingAs($this->user)->postJson("/api/v1/transactions/{$leg->id}/settle", ['account_id' => $this->savings->id])
            ->assertOk()
            ->assertJsonPath('transactions.0.id', $leg->id)
            ->assertJsonPath('transactions.1.id', $waiting->id);

        $this->assertSame([$leg->id, $waiting->id], [Transfer::sole()->out_transaction_id, Transfer::sole()->in_transaction_id]);
        $this->assertSame(2, Transaction::count());
    }

    public function test_settling_on_an_account_with_nothing_waiting_makes_the_other_leg(): void
    {
        $leg = $this->leg($this->savings, Transaction::IN, 2000, '2026-12-01 10:00:00');

        $this->actingAs($this->user)->postJson("/api/v1/transactions/{$leg->id}/settle", ['account_id' => $this->everyday->id])
            ->assertOk()
            ->assertJsonPath('transactions.1.id', $leg->id)
            ->assertJsonPath('transactions.0.transfer.from.id', $this->everyday->id);

        $made = Transfer::sole()->outTransaction;
        $this->assertSame([Transaction::TRANSFER, Transaction::OUT, 2000.0, $this->everyday->id], [$made->kind, $made->direction, $made->amount, $made->account_id]);
        $this->assertSame('2026-12-01 10:00:00', $made->created_at->format('Y-m-d H:i:s'));
    }

    public function test_settling_as_an_account_not_tracked_makes_it_one_sided(): void
    {
        $leg = $this->leg($this->everyday, Transaction::OUT, 2000, '2026-12-01 10:00:00');

        $this->actingAs($this->user)->postJson("/api/v1/transactions/{$leg->id}/settle", ['untracked' => true])
            ->assertOk()
            ->assertJsonCount(1, 'transactions')
            ->assertJsonPath('transactions.0.transfer.untracked', true)
            ->assertJsonPath('transactions.0.transfer.waiting', false);

        $this->assertSame([$leg->id, null], [Transfer::sole()->out_transaction_id, Transfer::sole()->in_transaction_id]);
    }

    public function test_settling_with_a_brand_makes_it_a_standard_transaction_shaped_like_any(): void
    {
        $out = $this->leg($this->everyday, Transaction::OUT, 2000, '2026-12-01 10:00:00');
        $in = $this->leg($this->savings, Transaction::IN, 15, '2026-12-01 10:00:00');

        $this->actingAs($this->user)->postJson("/api/v1/transactions/{$out->id}/settle", ['brand_id' => $this->shop->id])
            ->assertOk()
            ->assertJsonPath('transactions.0.brand.name', 'Corner Shop')
            ->assertJsonPath('transactions.0.transfer', null);
        $this->assertSame([Transaction::STANDARD, $this->shop->id, 2000.0, Transaction::OUT], [$out->fresh()->kind, $out->fresh()->brand_id, $out->fresh()->amount, $out->fresh()->direction]);

        // Money in at a spending brand is a refund: stored negative there
        $this->actingAs($this->user)->postJson("/api/v1/transactions/{$in->id}/settle", ['brand_id' => $this->shop->id])->assertOk();
        $this->assertSame([-15.0, Transaction::OUT], [$in->fresh()->amount, $in->fresh()->direction]);
        $this->assertSame(0, Transfer::count());
    }

    public function test_settling_needs_one_answer_and_a_waiting_leg(): void
    {
        $leg = $this->leg($this->everyday, Transaction::OUT, 2000, '2026-12-01 10:00:00');
        $standard = $this->standard($this->shop, $this->everyday, Transaction::OUT, 20, '2026-12-01 10:00:00');

        $this->actingAs($this->user)->postJson("/api/v1/transactions/{$leg->id}/settle", [])->assertUnprocessable()->assertJsonValidationErrors(['account_id']);
        $this->actingAs($this->user)->postJson("/api/v1/transactions/{$leg->id}/settle", ['untracked' => true, 'brand_id' => $this->shop->id])->assertUnprocessable();
        $this->actingAs($this->user)->postJson("/api/v1/transactions/{$leg->id}/settle", ['account_id' => $this->everyday->id])->assertUnprocessable()->assertJsonValidationErrors(['account_id']);
        $this->actingAs($this->user)->postJson("/api/v1/transactions/{$standard->id}/settle", ['untracked' => true])->assertUnprocessable()->assertJsonValidationErrors(['id']);

        $this->assertSame(0, Transfer::count());
    }

    public function test_a_leg_is_changed_as_a_transfer_not_as_a_transaction(): void
    {
        $transfer = $this->transfer($this->everyday, $this->savings, 300, '2026-12-10 08:15:00');

        $this->actingAs($this->user)->putJson("/api/v1/transactions/{$transfer->out_transaction_id}", [
            'amount' => 300, 'brand_id' => $this->shop->id, 'created_at' => '2026-12-10',
        ])->assertUnprocessable()->assertJsonValidationErrors(['id']);

        $this->actingAs($this->user)->putJson('/api/v1/transactions/brand', [
            'ids' => [$transfer->out_transaction_id], 'brand_id' => $this->shop->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['ids']);

        // Moving a leg onto its other side's account would make the transfer go nowhere
        $this->actingAs($this->user)->putJson('/api/v1/transactions/account', [
            'ids' => [$transfer->out_transaction_id], 'account_id' => $this->savings->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['account_id']);

        $this->actingAs($this->user)->putJson('/api/v1/transactions/account', [
            'ids' => [$transfer->out_transaction_id], 'account_id' => $this->card->id,
        ])->assertOk();

        $this->assertNull($transfer->outTransaction->fresh()->brand_id);
        $this->assertSame($this->card->id, $transfer->outTransaction->fresh()->account_id);
    }

    private function transfer(Account $from, Account $to, float $amount, string $at): Transfer
    {
        return Transfer::query()->create([
            'out_transaction_id' => $this->leg($from, Transaction::OUT, $amount, $at)->id,
            'in_transaction_id' => $this->leg($to, Transaction::IN, $amount, $at)->id,
        ]);
    }

    private function leg(?Account $account, string $direction, float $amount, string $at): Transaction
    {
        return Transaction::query()->create([
            'amount' => $amount,
            'account_id' => $account?->id,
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
