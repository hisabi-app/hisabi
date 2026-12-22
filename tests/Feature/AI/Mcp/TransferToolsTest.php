<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\AccountService;
use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\AddTransfer;
use App\Domains\AI\Mcp\Tools\ConfirmDelete;
use App\Domains\AI\Mcp\Tools\DeleteTransaction;
use App\Domains\AI\Mcp\Tools\DeleteTransfer;
use App\Domains\AI\Mcp\Tools\DismissTransfer;
use App\Domains\AI\Mcp\Tools\FindTransactions;
use App\Domains\AI\Mcp\Tools\LinkTransfer;
use App\Domains\AI\Mcp\Tools\Overview;
use App\Domains\AI\Mcp\Tools\SettleTransfer;
use App\Domains\AI\Mcp\Tools\Spending;
use App\Domains\AI\Mcp\Tools\Transactions;
use App\Domains\AI\Mcp\Tools\UndoChange;
use App\Domains\AI\Mcp\Tools\UnlinkTransfer;
use App\Domains\AI\Mcp\Tools\UpdateTransaction;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Home\Services\HomeService;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\TransactionService;
use App\Domains\Transfer\Models\Transfer;
use App\Domains\Transfer\Models\TransferDismissal;
use App\Domains\Transfer\Services\TransferMatcher;
use App\Domains\Transfer\Services\TransferService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The transfer tools: money moved between the owner's accounts added, linked, unlinked, settled, dismissed and
 * deleted from an AI app, each undoable whole; and transfers read back as transfers, never spending. Invented
 * accounts, brands and amounts.
 */
class TransferToolsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Account $everyday;
    private Account $savings;
    private Account $card;
    private Brand $shop;
    private Brand $employer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->connect('Claude');

        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT, 'currency' => 'AED']);
        $this->savings = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS, 'currency' => 'AED']);
        $this->card = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD, 'currency' => 'AED']);
        $this->shop = Brand::factory()->create([
            'name' => 'Corner Shop',
            'category_id' => Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES])->id,
        ]);
        $this->employer = Brand::factory()->create([
            'name' => 'Acme Payroll',
            'category_id' => Category::factory()->create(['name' => 'Pay', 'type' => Category::INCOME])->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_add_transfer_makes_both_sides_linked_never_spending_and_undo_takes_it_away(): void
    {
        $before = $this->snapshot();

        $response = HisabiServer::tool(AddTransfer::class, [
            'from' => 'Everyday',
            'to' => (string) $this->card->id,
            'amount' => 1200,
            'date' => '2026-12-18',
            'note' => 'December bill',
        ])->assertOk()->assertStructuredContentPaths([
            'transfer.label' => 'Card payment',
            'transfer.from' => 'Everyday',
            'transfer.to' => 'Travel card',
            'transfer.amount' => 1200,
            'transfer.received_amount' => 1200,
            'transfer.date' => '2026-12-18',
            'transfer.note' => 'December bill',
            'transfer.untracked' => false,
            'change.summary' => 'Added a card payment of 1,200.00 from Everyday to Travel card',
            'currency' => 'AED',
        ]);

        $transfer = Transfer::sole();
        $out = Transaction::query()->findOrFail($transfer->out_transaction_id);
        $in = Transaction::query()->findOrFail($transfer->in_transaction_id);
        $this->assertSame([$out->id, $in->id], [$this->value($response, 'transfer.out_transaction_id'), $this->value($response, 'transfer.in_transaction_id')]);
        $this->assertSame([Transaction::TRANSFER, Transaction::OUT, $this->everyday->id, 1200.0, null], [$out->kind, $out->direction, $out->account_id, $out->amount, $out->brand_id]);
        $this->assertSame([Transaction::TRANSFER, Transaction::IN, $this->card->id, 1200.0, null], [$in->kind, $in->direction, $in->account_id, $in->amount, $in->brand_id]);
        $this->assertSame('2026-12-18 00:00:00', $out->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('December bill', $in->note);
        $this->assertSame('Added a card payment of 1,200.00 from Everyday to Travel card', $this->lastChange()->description);

        // Never spending
        HisabiServer::tool(Spending::class, ['from' => '2026-12-01', 'to' => '2026-12-20'])->assertOk()->assertStructuredContentPath('total', 0);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_add_transfer_takes_todays_time_and_refuses_what_it_cannot_record(): void
    {
        HisabiServer::tool(AddTransfer::class, ['from' => 'Everyday', 'to' => 'Rainy day', 'amount' => 50, 'date' => '2026-12-20', 'time' => '09:15'])->assertOk();
        $this->assertSame('2026-12-20 09:15:00', Transaction::query()->orderBy('id')->first()->created_at->format('Y-m-d H:i:s'));
        $count = Transaction::count();

        $closed = Account::factory()->create(['name' => 'Old current', 'closed_on' => '2026-06-30']);

        foreach ([
            [['to' => 'Everyday'], 'A transfer moves money between two different accounts.'],
            [['to' => 'Old current'], 'Old current was closed on 2026-06-30'],
            [['to' => 'Nowhere'], 'No account matches "Nowhere".'],
            [['date' => '2026-12-22'], '2026-12-22 is in the future.'],
            [['amount' => 0], 'The amount is a positive number'],
            [['received_amount' => 180], 'Everyday and Rainy day are both in AED, so what arrived is what left.'],
        ] as [$change, $error]) {
            HisabiServer::tool(AddTransfer::class, [...['from' => 'Everyday', 'to' => 'Rainy day', 'amount' => 200, 'date' => '2026-12-19'], ...$change])
                ->assertHasErrors([$error]);
        }

        $this->assertSame($count, Transaction::count());
        $this->assertNotNull($closed->fresh());
    }

    public function test_link_transfer_links_two_transactions_keeping_their_brands_and_undo_puts_them_back(): void
    {
        $out = $this->standard($this->shop, $this->everyday, Transaction::OUT, 500, '2026-12-15 09:00:00');
        $in = $this->standard($this->employer, $this->savings, Transaction::IN, 500, '2026-12-16 08:00:00');
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(LinkTransfer::class, ['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id])
            ->assertOk()
            ->assertStructuredContentPaths([
                'transfer.label' => 'Transfer',
                'transfer.from' => 'Everyday',
                'transfer.to' => 'Rainy day',
                'transfer.out_transaction_id' => $out->id,
                'transfer.in_transaction_id' => $in->id,
                'change.summary' => 'Linked 500.00 from Everyday to Rainy day as a transfer',
            ]), 'change.group');

        $transfer = Transfer::sole();
        $this->assertSame([$this->shop->id, $this->employer->id], [(int) $transfer->out_brand_id, (int) $transfer->in_brand_id]);
        $this->assertTrue($out->fresh()->isLeg());
        $this->assertNull($in->fresh()->brand_id);

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_link_transfer_refuses_what_is_not_a_transfer_and_undo_refuses_once_a_side_is_gone(): void
    {
        $out = $this->standard($this->shop, $this->everyday, Transaction::OUT, 500, '2026-12-15 09:00:00');
        $sameAccount = $this->standard($this->employer, $this->everyday, Transaction::IN, 500, '2026-12-16 08:00:00');
        $in = $this->standard($this->employer, $this->savings, Transaction::IN, 500, '2026-12-16 08:00:00');

        HisabiServer::tool(LinkTransfer::class, ['out_transaction_id' => $out->id, 'in_transaction_id' => $sameAccount->id])
            ->assertHasErrors(['Both are on the same account']);
        HisabiServer::tool(LinkTransfer::class, ['out_transaction_id' => $in->id, 'in_transaction_id' => $out->id])
            ->assertHasErrors(['This one brought money in.']);
        HisabiServer::tool(LinkTransfer::class, ['out_transaction_id' => $out->id, 'in_transaction_id' => 999])
            ->assertHasErrors(['No transaction has id 999.']);
        $this->assertSame(0, Transfer::count());

        $group = $this->value(HisabiServer::tool(LinkTransfer::class, ['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id])->assertOk(), 'change.group');

        // Deleted in Hisabi since: the other side stays one-sided, and undo can't bring the pair back as it was
        app(TransactionService::class)->delete($out->id);
        $after = $this->snapshot();

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertHasErrors(["Transaction {$out->id} has been deleted since."]);

        $this->assertEquals($after, $this->snapshot());
    }

    public function test_unlink_transfer_gives_both_sides_their_brands_back_and_undo_links_them_again(): void
    {
        $out = $this->standard($this->shop, $this->everyday, Transaction::OUT, 500, '2026-12-15 09:00:00');
        $in = $this->standard($this->employer, $this->savings, Transaction::IN, 500, '2026-12-16 08:00:00');
        app(TransferService::class)->link($out->id, $in->id);
        $before = $this->snapshot();

        // By either side's id
        $response = HisabiServer::tool(UnlinkTransfer::class, ['transaction_id' => $in->id])
            ->assertOk()
            ->assertStructuredContentPaths([
                'transactions.0.id' => $out->id,
                'transactions.0.brand' => 'Corner Shop',
                'transactions.0.direction' => Transaction::OUT,
                'transactions.1.id' => $in->id,
                'transactions.1.brand' => 'Acme Payroll',
                'change.summary' => 'Unlinked the transfer of 500.00 from Everyday to Rainy day',
            ])
            ->assertStructuredContentPath('without_brand', null);

        $this->assertSame(0, Transfer::count());
        $this->assertSame(Transaction::STANDARD, $out->fresh()->kind);
        // Not suggested again
        $this->assertSame(1, TransferDismissal::query()->where('out_transaction_id', $out->id)->where('in_transaction_id', $in->id)->count());

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_unlink_transfer_says_when_a_side_has_no_brand_and_refuses_a_waiting_side(): void
    {
        $transfer = app(TransferService::class)->create($this->everyday->id, $this->savings->id, 300, null, '2026-12-10 09:00:00');

        HisabiServer::tool(UnlinkTransfer::class, ['id' => $transfer->id])
            ->assertOk()
            ->assertStructuredContentPaths(['transactions.0.brand' => 'No brand', 'transactions.1.brand' => 'No brand'])
            ->assertStructuredContentPath('without_brand', fn (string $note) => str_contains($note, 'shows in Needs you'));

        $waiting = $this->leg($this->everyday, Transaction::OUT, 90, '2026-12-01 09:00:00');

        HisabiServer::tool(UnlinkTransfer::class, ['transaction_id' => $waiting->id])->assertHasErrors(['waiting for its other side']);
        HisabiServer::tool(UnlinkTransfer::class, ['id' => 999])->assertHasErrors(['No transfer has id 999.']);
        HisabiServer::tool(UnlinkTransfer::class, [])->assertHasErrors(['Give the transfer\'s id, or transaction_id']);
    }

    public function test_settle_transfer_to_an_account_makes_its_other_side_and_undo_takes_it_away(): void
    {
        $leg = $this->leg($this->everyday, Transaction::OUT, 300, '2026-12-10 09:00:00');
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(SettleTransfer::class, ['transaction_id' => $leg->id, 'account' => 'Rainy day'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'transaction.id' => $leg->id,
                'transaction.brand' => 'Transfer',
                'transaction.transfer.from' => 'Everyday',
                'transaction.transfer.to' => 'Rainy day',
                'transaction.transfer.waiting' => false,
                'change.summary' => 'Said 300.00 out of Everyday went to Rainy day',
            ]), 'change.group');

        $made = Transaction::query()->findOrFail(Transfer::sole()->in_transaction_id);
        $this->assertSame([$this->savings->id, Transaction::IN, 300.0], [$made->account_id, $made->direction, $made->amount]);

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_settle_transfer_links_the_side_waiting_there_and_undo_leaves_it_waiting_again(): void
    {
        $leg = $this->leg($this->everyday, Transaction::OUT, 300, '2026-12-10 09:00:00');
        $there = $this->leg($this->savings, Transaction::IN, 300, '2026-12-12 08:00:00');
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(SettleTransfer::class, ['transaction_id' => $leg->id, 'account' => (string) $this->savings->id])
            ->assertOk()
            ->assertStructuredContentPath('transaction.transfer.other_leg_id', $there->id), 'change.group');

        $this->assertSame(2, Transaction::count());

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($there->fresh()->linkedTransfer());
    }

    public function test_settle_transfer_to_an_account_the_owner_does_not_track_and_back(): void
    {
        $leg = $this->leg($this->savings, Transaction::IN, 700, '2026-12-05 09:00:00');
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(SettleTransfer::class, ['transaction_id' => $leg->id, 'untracked' => true])
            ->assertOk()
            ->assertStructuredContentPaths([
                'transaction.transfer.untracked' => true,
                'transaction.transfer.from' => null,
                'transaction.transfer.to' => 'Rainy day',
                'change.summary' => 'Said 700.00 into Rainy day came from an account you don\'t track',
            ]), 'change.group');

        $this->assertTrue(Transfer::sole()->isOneSided());

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_settle_transfer_at_a_brand_makes_it_an_ordinary_transaction_a_refund_when_money_came_in(): void
    {
        $leg = $this->leg($this->everyday, Transaction::IN, 80, '2026-12-05 09:00:00');
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(SettleTransfer::class, ['transaction_id' => $leg->id, 'brand' => 'Corner Shop'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'transaction.brand' => 'Corner Shop',
                'transaction.category' => 'Groceries',
                'transaction.amount' => -80,
                'change.summary' => 'Said 80.00 into Everyday was at Corner Shop, not a transfer',
            ]), 'change.group');

        // Money in at a spending brand: a refund, stored negative so the category nets it
        $settled = $leg->fresh();
        $this->assertSame([Transaction::STANDARD, $this->shop->id, -80.0], [$settled->kind, $settled->brand_id, $settled->amount]);
        $this->assertTrue($settled->movesIn());
        $this->assertSame(0, Transfer::count());

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_settle_transfer_refuses_what_it_cannot_settle(): void
    {
        $leg = $this->leg($this->everyday, Transaction::OUT, 300, '2026-12-10 09:00:00');
        $linked = app(TransferService::class)->create($this->everyday->id, $this->savings->id, 40, null, '2026-12-11');
        $standard = $this->standard($this->shop, $this->everyday, Transaction::OUT, 12, '2026-12-11 10:00:00');
        Account::factory()->create(['name' => 'Old current', 'closed_on' => '2026-06-30']);

        foreach ([
            [['transaction_id' => $leg->id], 'Give exactly one of: account'],
            [['transaction_id' => $leg->id, 'account' => 'Rainy day', 'untracked' => true], 'Give exactly one of: account'],
            [['transaction_id' => $leg->id, 'account' => 'Everyday'], 'That\'s the account it\'s on.'],
            [['transaction_id' => $leg->id, 'account' => 'Old current'], 'Old current was closed on 2026-06-30'],
            [['transaction_id' => $linked->out_transaction_id, 'untracked' => true], 'This side isn\'t waiting'],
            [['transaction_id' => $standard->id, 'untracked' => true], "Transaction {$standard->id} isn't part of a transfer"],
        ] as [$arguments, $error]) {
            HisabiServer::tool(SettleTransfer::class, $arguments)->assertHasErrors([$error]);
        }

        $this->assertSame(1, Transfer::count());
        $this->assertNull($this->lastChange());
    }

    public function test_dismiss_transfer_stops_a_pair_being_suggested_and_undo_suggests_it_again(): void
    {
        $out = $this->standard($this->shop, $this->everyday, Transaction::OUT, 250, '2026-12-15 09:00:00');
        $in = $this->standard($this->employer, $this->savings, Transaction::IN, 250, '2026-12-16 08:00:00');
        $this->assertSame(1, app(TransferMatcher::class)->suggestions()['count']);
        $before = $this->snapshot();

        // Either way round
        $group = $this->value(HisabiServer::tool(DismissTransfer::class, ['out_transaction_id' => $in->id, 'in_transaction_id' => $out->id])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Said 250.00 out of Everyday and 250.00 into Rainy day aren\'t a transfer'), 'change.group');

        $this->assertSame(0, app(TransferMatcher::class)->suggestions()['count']);
        $this->assertSame([$out->id, $in->id], [(int) TransferDismissal::sole()->out_transaction_id, (int) TransferDismissal::sole()->in_transaction_id]);

        // Again changes nothing
        HisabiServer::tool(DismissTransfer::class, ['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id])
            ->assertOk()
            ->assertStructuredContentPath('already', fn (string $note) => str_contains($note, 'nothing changed'));
        $this->assertSame(1, TransferDismissal::count());

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
        $this->assertSame(1, app(TransferMatcher::class)->suggestions()['count']);
    }

    public function test_dismiss_transfer_refuses_a_linked_pair_and_two_of_one_way(): void
    {
        $transfer = app(TransferService::class)->create($this->everyday->id, $this->savings->id, 300, null, '2026-12-10');
        $other = $this->standard($this->shop, $this->savings, Transaction::OUT, 300, '2026-12-10 10:00:00');

        HisabiServer::tool(DismissTransfer::class, ['out_transaction_id' => $transfer->out_transaction_id, 'in_transaction_id' => $transfer->in_transaction_id])
            ->assertHasErrors(['These two are linked as a transfer.']);
        HisabiServer::tool(DismissTransfer::class, ['out_transaction_id' => $transfer->out_transaction_id, 'in_transaction_id' => $other->id])
            ->assertHasErrors(['Both moved money out']);

        $this->assertSame(0, TransferDismissal::count());
    }

    public function test_delete_transfer_takes_two_steps_deletes_both_sides_and_undo_brings_everything_back(): void
    {
        $transfer = app(TransferService::class)->create($this->everyday->id, $this->card->id, 1200, null, '2026-12-18 09:00:00', 'Bill');
        // The SMS one side was read from, and a pair said not to be a transfer, both go with it and come back
        Sms::factory()->create(['body' => 'Paid the card', 'transaction_id' => $transfer->out_transaction_id]);
        $other = $this->standard($this->shop, $this->savings, Transaction::OUT, 1200, '2026-12-18 10:00:00');
        TransferDismissal::query()->create(['out_transaction_id' => $other->id, 'in_transaction_id' => $transfer->in_transaction_id]);

        // A side has no delete of its own
        HisabiServer::tool(DeleteTransaction::class, ['id' => $transfer->out_transaction_id])
            ->assertHasErrors(["call delete_transfer with transaction_id {$transfer->out_transaction_id}"]);
        HisabiServer::tool(UpdateTransaction::class, ['id' => $transfer->in_transaction_id, 'amount' => 10])
            ->assertHasErrors(['unlink_transfer gives both sides back as ordinary transactions']);

        $before = $this->snapshot();

        $response = HisabiServer::tool(DeleteTransfer::class, ['transaction_id' => $transfer->in_transaction_id])
            ->assertOk()
            ->assertStructuredContentPaths([
                'would_delete' => 'the card payment of 1,200.00 from Everyday to Travel card on 2026-12-18',
                'transfer.id' => $transfer->id,
                'transfer.label' => 'Card payment',
            ])
            ->assertStructuredContentPath('confirmation_id', fn ($id) => Str::isUuid($id));

        // The first step changes nothing
        $this->assertEquals($before, $this->snapshot());

        $group = $this->value(HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->value($response, 'confirmation_id')])
            ->assertOk()
            ->assertStructuredContentPaths([
                'deleted' => 'the card payment of 1,200.00 from Everyday to Travel card on 2026-12-18',
                'change.summary' => 'Deleted the card payment of 1,200.00 from Everyday to Travel card (18 Dec)',
            ]), 'change.group');

        $this->assertSame(0, Transfer::count());
        $this->assertSame([$other->id], Transaction::query()->pluck('id')->all());
        $this->assertSame(0, TransferDismissal::count());

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_delete_transfer_deletes_a_waiting_side_on_its_own_and_undo_brings_it_back(): void
    {
        $waiting = $this->leg($this->everyday, Transaction::OUT, 90, '2026-12-01 09:00:00');
        $before = $this->snapshot();

        $confirmation = $this->value(HisabiServer::tool(DeleteTransfer::class, ['transaction_id' => $waiting->id])
            ->assertOk()
            ->assertStructuredContentPaths([
                'would_delete' => '90.00 out of Everyday on 2026-12-01, waiting for its other side',
                'transaction.id' => $waiting->id,
                'transaction.transfer.waiting' => true,
            ]), 'confirmation_id');

        $group = $this->value(HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Deleted 90.00 out of Everyday (1 Dec)'), 'change.group');

        $this->assertSame(0, Transaction::count());

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_delete_transfer_refuses_once_it_changed_since_and_undo_refuses_once_an_account_is_gone(): void
    {
        $transfer = app(TransferService::class)->create($this->everyday->id, $this->card->id, 1200, null, '2026-12-18 09:00:00');
        $confirmation = $this->value(HisabiServer::tool(DeleteTransfer::class, ['id' => $transfer->id])->assertOk(), 'confirmation_id');

        app(TransferService::class)->update($transfer->id, $this->everyday->id, $this->card->id, 1250, null, '2026-12-18');

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertHasErrors(['That transfer has changed since: it\'s now the card payment of 1,250.00 from Everyday to Travel card on 2026-12-18.']);
        $this->assertSame(1, Transfer::count());

        $confirmation = $this->value(HisabiServer::tool(DeleteTransfer::class, ['id' => $transfer->id])->assertOk(), 'confirmation_id');
        $group = $this->value(HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])->assertOk(), 'change.group');

        // The card is deleted in Hisabi since: its side can't come back onto it
        app(AccountService::class)->delete($this->card->id);

        HisabiServer::tool(UndoChange::class, ['group' => $group])
            ->assertHasErrors(["Account {$this->card->id} has been deleted since, so Transaction {$transfer->in_transaction_id} can't come back."]);
        $this->assertSame(0, Transfer::count());
        $this->assertSame(0, Transaction::count());
    }

    public function test_find_transactions_shows_each_side_with_its_transfer_and_lists_transfers_by_kind(): void
    {
        $transfer = app(TransferService::class)->create($this->everyday->id, $this->savings->id, 400, null, '2026-12-12 09:00:00');
        $waiting = $this->leg($this->card, Transaction::IN, 90, '2026-12-01 09:00:00');
        $purchase = $this->standard($this->shop, $this->everyday, Transaction::OUT, 45, '2026-12-14 18:00:00');

        $response = HisabiServer::tool(FindTransactions::class, ['kind' => 'transfer'])->assertOk()->assertStructuredContentPath('count', 3);
        $rows = collect($this->value($response, 'transactions'))->keyBy('id');

        $this->assertSame([
            'id' => $transfer->out_transaction_id,
            'date' => '2026-12-12',
            'amount' => 400,
            'brand' => 'Transfer',
            'category' => null,
            'type' => null,
            'account' => 'Everyday',
            'direction' => Transaction::OUT,
            'note' => null,
            'transfer' => [
                'id' => $transfer->id,
                'label' => 'Transfer',
                'from' => 'Everyday',
                'to' => 'Rainy day',
                'other_leg_id' => $transfer->in_transaction_id,
                'waiting' => false,
                'untracked' => false,
            ],
        ], $rows[$transfer->out_transaction_id]);
        $this->assertSame($transfer->out_transaction_id, $rows[$transfer->in_transaction_id]['transfer']['other_leg_id']);
        $this->assertSame(['id' => null, 'label' => 'Card payment', 'from' => null, 'to' => 'Travel card', 'other_leg_id' => null, 'waiting' => true, 'untracked' => false], $rows[$waiting->id]['transfer']);

        HisabiServer::tool(FindTransactions::class, ['kind' => 'standard'])->assertOk()->assertStructuredContentPaths(['count' => 1, 'transactions.0.id' => $purchase->id]);
        $this->assertArrayNotHasKey('transfer', $this->value(HisabiServer::tool(FindTransactions::class, ['kind' => 'standard']), 'transactions.0'));
        HisabiServer::tool(FindTransactions::class, ['kind' => 'card'])->assertHasErrors(['The kind is transfer or standard.']);

        // Ask's figures and lists, the kiosk's too, never see a side of a transfer
        HisabiServer::tool(Transactions::class, ['from' => '2026-12-01', 'to' => '2026-12-20'])->assertOk()->assertStructuredContentPaths([
            'count' => 1,
            'total' => 45,
            'transactions.0.id' => $purchase->id,
        ]);
        HisabiServer::tool(Spending::class, ['from' => '2026-12-01', 'to' => '2026-12-20'])->assertOk()->assertStructuredContentPath('total', 45);
    }

    public function test_overview_lists_pairs_that_look_like_a_transfer_and_sides_still_waiting(): void
    {
        $out = $this->standard($this->shop, $this->everyday, Transaction::OUT, 250, '2026-12-15 09:00:00');
        $in = $this->standard($this->employer, $this->savings, Transaction::IN, 250, '2026-12-16 08:00:00');
        $waiting = $this->leg($this->everyday, Transaction::OUT, 90, '2026-12-01 09:00:00');

        $needsYou = collect($this->value(HisabiServer::tool(Overview::class, [])->assertOk(), 'needs_you'))->keyBy('kind');
        $home = app(HomeService::class)->getHome($this->owner)['needs_you'];

        $this->assertSame([
            'kind' => 'transfers',
            'count' => 1,
            'pairs' => [[
                'out' => ['id' => $out->id, 'date' => '2026-12-15', 'amount' => 250, 'brand' => 'Corner Shop', 'account' => 'Everyday'],
                'in' => ['id' => $in->id, 'date' => '2026-12-16', 'amount' => 250, 'brand' => 'Acme Payroll', 'account' => 'Rainy day'],
            ]],
        ], $needsYou['transfers']);
        $this->assertSame($home['transfers']['count'], $needsYou['transfers']['count']);
        $this->assertSame([
            'kind' => 'waiting_legs',
            'count' => 1,
            'legs' => [['id' => $waiting->id, 'date' => '2026-12-01', 'amount' => 90, 'direction' => Transaction::OUT, 'account' => 'Everyday']],
        ], $needsYou['waiting_legs']);
        $this->assertSame($home['waiting_legs']['count'], $needsYou['waiting_legs']['count']);

        // Sorted out, they leave
        HisabiServer::tool(DismissTransfer::class, ['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id])->assertOk();
        HisabiServer::tool(SettleTransfer::class, ['transaction_id' => $waiting->id, 'untracked' => true])->assertOk();

        $kinds = array_column($this->value(HisabiServer::tool(Overview::class, [])->assertOk(), 'needs_you'), 'kind');
        $this->assertNotContains('transfers', $kinds);
        $this->assertNotContains('waiting_legs', $kinds);
    }

    public function test_a_connection_that_may_only_see_has_no_transfer_tools(): void
    {
        $leg = $this->leg($this->everyday, Transaction::OUT, 90, '2026-12-01 09:00:00');
        $this->connect('ChatGPT', ['mcp:read']);

        HisabiServer::tool(AddTransfer::class, ['from' => 'Everyday', 'to' => 'Rainy day', 'amount' => 10, 'date' => '2026-12-19'])->assertNotRegistered();
        HisabiServer::tool(SettleTransfer::class, ['transaction_id' => $leg->id, 'untracked' => true])->assertNotRegistered();
        HisabiServer::tool(DeleteTransfer::class, ['transaction_id' => $leg->id])->assertNotRegistered();

        $this->assertSame(1, Transaction::count());
        $this->assertSame(0, Transfer::count());
    }

    // A side of a transfer waiting for its other one, as a transfer SMS leaves it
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

    private function standard(Brand $brand, Account $account, string $direction, float $amount, string $at): Transaction
    {
        return Transaction::query()->create([
            'amount' => $amount,
            'brand_id' => $brand->id,
            'account_id' => $account->id,
            'direction' => $direction,
            'created_at' => $at,
        ]);
    }
}
