<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Account\Services\AccountService;
use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\ApplyImport;
use App\Domains\AI\Mcp\Tools\PreviewImport;
use App\Domains\AI\Mcp\Tools\UndoChange;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Category\Models\Category;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Domains\Transaction\Services\TransactionService;
use App\Domains\Transfer\Models\Transfer;
use App\Domains\Transfer\Services\TransferService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Server\Testing\TestResponse;
use Tests\TestCase;

/**
 * Importing a statement of one account: matched against that account's transactions and those on no account (which
 * then go on it), new lines added on it in their direction, and transfer lines added as sides of transfers. Every
 * account, merchant and amount here is made up.
 */
class ImportAccountsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    // A credit template's own text, as a stored SMS keeps it: it says the money came in
    private const CREDIT_TEMPLATE = '{brand} of AED {amount} has been credited to your {account} on {date} {time}.';

    private Account $everyday;
    private Account $savings;
    private Account $card;
    private Brand $cornerShop;
    private Brand $salary;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->connect('Claude');
        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]);
        $this->savings = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS]);
        $this->card = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD]);
        $this->cornerShop = Brand::factory()->create([
            'name' => 'Corner Shop',
            'category_id' => Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES])->id,
        ]);
        $this->salary = Brand::factory()->create([
            'name' => 'Salary',
            'category_id' => Category::factory()->create(['name' => 'Income', 'type' => Category::INCOME])->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_statements_account_is_required_once_an_open_account_exists(): void
    {
        $line = $this->line('2026-12-06', 80, 'CORNER SHOP DXB');
        Account::factory()->create(['name' => 'Old current', 'closed_on' => '2026-06-30']);

        HisabiServer::tool(PreviewImport::class, ['lines' => [$line]])
            ->assertHasErrors(['Give the statement\'s account, by name or id: Everyday, Rainy day or Travel card.']);
        HisabiServer::tool(PreviewImport::class, ['account' => 'Old current', 'lines' => [$line]])
            ->assertHasErrors(['Old current was closed on 2026-06-30']);
        HisabiServer::tool(PreviewImport::class, ['account' => 'Nowhere', 'lines' => [$line]])
            ->assertHasErrors(['No account matches "Nowhere".']);

        $this->preview('Everyday', [$line])
            ->assertOk()
            ->assertStructuredContentPaths([
                'account' => 'Everyday',
                'lines.0.status' => 'new',
                'lines.0.account' => 'Everyday',
                'lines.0.direction' => Transaction::OUT,
            ]);

        $this->preview((string) $this->card->id, [$line])->assertOk()->assertStructuredContentPath('account', 'Travel card');
    }

    public function test_matched_transactions_on_no_account_go_on_it_and_undo_takes_them_off(): void
    {
        $onNone = $this->fromSms($this->transaction($this->cornerShop, null, 45, '2026-12-03 18:42:05'));
        // Stored as money out before accounts, though its SMS says the money came in
        $credit = $this->fromSms($this->transaction($this->cornerShop, null, 20, '2026-12-04 10:00:00'), self::CREDIT_TEMPLATE);
        $onIt = $this->transaction($this->cornerShop, $this->everyday, 30, '2026-12-05 12:00:00');
        // On another account: never this statement's
        $elsewhere = $this->fromSms($this->transaction($this->cornerShop, $this->savings, 80, '2026-12-06 09:00:00'));
        $before = $this->snapshot();

        $previewId = $this->value($this->preview('Everyday', [
            $this->line('2026-12-03', 45, 'POS CORNER SHOP DXB'),
            $this->line('2026-12-04', 20, 'CORNER SHOP REFUND'),
            $this->line('2026-12-05', 30, 'CORNER SHOP DXB'),
            $this->line('2026-12-06', 80, 'CORNER SHOP DXB'),
        ])->assertOk()->assertStructuredContentPaths([
            'counts.matched' => 3,
            'counts.new' => 1,
            'lines.0.transaction.id' => $onNone->id,
            'lines.0.transaction.account' => null,
            'lines.0.puts_on_account' => true,
            'lines.1.transaction.id' => $credit->id,
            'lines.1.puts_on_account' => true,
            'lines.2.transaction.id' => $onIt->id,
            'lines.2.transaction.account' => 'Everyday',
            'lines.3.status' => 'new',
            'lines.3.account' => 'Everyday',
        ])->assertStructuredContentPath('lines.2.puts_on_account', null), 'preview_id');

        $response = HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])
            ->assertOk()
            ->assertStructuredContentPaths([
                'account' => 'Everyday',
                'put_on_account' => [['index' => 0, 'transaction_id' => $onNone->id], ['index' => 1, 'transaction_id' => $credit->id]],
                'added.0.index' => 3,
                'added.0.transaction.account' => 'Everyday',
                'change.summary' => 'Imported 1 transaction from a statement on Everyday, and put 2 already in Hisabi on it',
            ]);

        $this->assertSame($this->everyday->id, $onNone->fresh()->account_id);
        // Read from its SMS as it goes on the account, as moving it in Hisabi does
        $this->assertSame([$this->everyday->id, Transaction::IN], [$credit->fresh()->account_id, $credit->fresh()->direction]);
        $this->assertSame($this->savings->id, $elsewhere->fresh()->account_id);
        $this->assertSame(2, Transaction::query()->where('amount', 80)->count());

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_a_transaction_put_on_the_account_brings_the_balance_its_sms_carries_and_undo_takes_it_away(): void
    {
        $onNone = $this->transaction($this->cornerShop, null, 47.35, '2026-12-03 18:42:05');
        Sms::factory()->create([
            'body' => 'Purchase of AED 47.35 with Debit Card ending 7777 at CORNER SHOP, DUBAI. Avl Balance is AED 3,210.40.',
            'transaction_id' => $onNone->id,
        ]);
        $before = $this->snapshot();

        $previewId = $this->value($this->preview('Everyday', [$this->line('2026-12-03', 47.35, 'POS CORNER SHOP DXB')])
            ->assertOk()
            ->assertStructuredContentPath('lines.0.puts_on_account', true), 'preview_id');

        $response = HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])->assertOk();

        $check = BalanceCheck::sole();
        $this->assertSame([$this->everyday->id, $onNone->id, 3210.4], [$check->account_id, $check->transaction_id, $check->balance]);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_undo_refuses_to_take_the_account_off_once_the_owner_moved_one_since(): void
    {
        $onNone = $this->fromSms($this->transaction($this->cornerShop, null, 45, '2026-12-03 18:42:05'));
        $previewId = $this->value($this->preview('Everyday', [$this->line('2026-12-03', 45, 'POS CORNER SHOP DXB')]), 'preview_id');
        $group = $this->value(HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])
            ->assertOk()
            ->assertStructuredContentPaths(['added' => [], 'change.summary' => 'Put 1 transaction from a statement on Everyday']), 'change.group');

        app(TransactionService::class)->changeAccount([$onNone->id], $this->savings->id);

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertHasErrors(["Transaction {$onNone->id} has been changed since."]);
        $this->assertSame($this->savings->id, $onNone->fresh()->account_id);
    }

    public function test_a_credit_line_is_money_in_and_a_refund_at_a_spending_brand(): void
    {
        $previewId = $this->value($this->preview('Everyday', [
            $this->line('2026-12-07', 25, 'CORNER SHOP REFUND', ['direction' => 'in']),
            $this->line('2026-12-01', 15000, 'SALARY ACME TRADING', ['brand' => 'Salary', 'direction' => 'in']),
            $this->line('2026-12-02', 15, 'CORNER SHOP DXB'),
        ])->assertOk()->assertStructuredContentPaths([
            'lines.0.direction' => Transaction::IN,
            'lines.0.brand' => 'Corner Shop',
            'lines.0.refund' => true,
            'lines.1.direction' => Transaction::IN,
            'lines.2.direction' => Transaction::OUT,
        ])->assertStructuredContentPath('lines.1.refund', null), 'preview_id');

        HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])->assertOk()->assertStructuredContentPaths([
            'added.0.transaction.amount' => -25,
            'added.1.transaction.amount' => 15000,
            'added.2.transaction.amount' => 15,
        ]);

        // Stored negative in Groceries, so the category nets it; the account still got the money
        $refund = Transaction::query()->where('amount', -25)->sole();
        $this->assertSame([$this->cornerShop->id, $this->everyday->id, Transaction::OUT], [$refund->brand_id, $refund->account_id, $refund->direction]);
        $this->assertTrue($refund->movesIn());
        $this->assertSame(Transaction::IN, Transaction::query()->where('amount', 15000)->value('direction'));
    }

    public function test_a_refund_reshaped_by_an_edit_still_moves_in_once_the_import_puts_it_on_the_account(): void
    {
        // An SMS credit read raw, before its account or real brand were known: +45/in, at a brand with no category
        $junk = Brand::factory()->create(['name' => 'Refund Ref 991', 'category_id' => null]);
        $refund = $this->fromSms(Transaction::query()->create([
            'brand_id' => $junk->id, 'amount' => 45, 'direction' => Transaction::IN, 'created_at' => '2026-12-04 10:00:00',
        ]), self::CREDIT_TEMPLATE);

        // The owner gives it its real (spending) brand in Hisabi: Transaction::shape() (B5) reshapes it into a
        // refund, stored negative with the brand's own direction (out) — the real way (movesIn()) still says "in"
        app(TransactionService::class)->update($refund->id, brandId: $this->cornerShop->id);
        $this->assertTrue($refund->fresh()->movesIn());
        $before = $this->snapshot();

        // The statement says the same: a 45 credit at Corner Shop
        $previewId = $this->value($this->preview('Everyday', [
            $this->line('2026-12-04', 45, 'CORNER SHOP REFUND', ['direction' => 'in']),
        ])->assertOk()->assertStructuredContentPaths(['lines.0.status' => 'matched', 'lines.0.puts_on_account' => true]), 'preview_id');

        $apply = HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])->assertOk();

        $refund->refresh();
        $this->assertSame($this->everyday->id, $refund->account_id);
        $this->assertSame(-45.0, $refund->amount);
        // B1: putOnAccount() used to write the credit template's raw "in" straight over this already-negative
        // amount (directionsFromSms() didn't know it had been reshaped), reading back as money OUT of Everyday
        $this->assertTrue($refund->movesIn(), 'the refund now reads as money out of Everyday');
        $this->assertSame(45.0, (float) DB::table('transactions')->where('account_id', $this->everyday->id)->selectRaw('SUM(' . Ledger::FLOW . ') as t')->value('t'));

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($apply, 'change.group')])->assertOk();
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_a_line_that_says_the_money_moved_the_other_way_is_never_matched_for_sure(): void
    {
        $purchase = $this->fromSms($this->transaction($this->cornerShop, null, 45, '2026-12-03 18:42:05'));
        $refund = $this->transaction($this->cornerShop, $this->everyday, -12, '2026-12-08 11:00:00');

        // A purchase stored as money out may still be a credit's (an older one's direction was guessed): never added again
        $this->preview('Everyday', [$this->line('2026-12-03', 45, 'CORNER SHOP DXB', ['direction' => 'in'])])
            ->assertOk()
            ->assertStructuredContentPaths(['lines.0.status' => 'unclear', 'lines.0.candidates.0.id' => $purchase->id]);

        // With the purchase's own line there too, each money matches its own way, and the credit left over is new
        $this->preview('Everyday', [
            $this->line('2026-12-03', 45, 'CORNER SHOP DXB', ['direction' => 'in']),
            $this->line('2026-12-08', 12, 'CORNER SHOP REFUND', ['direction' => 'in']),
            $this->line('2026-12-03', 45, 'CORNER SHOP DXB', ['direction' => 'out']),
        ])->assertOk()->assertStructuredContentPaths([
            'lines.0.status' => 'new',
            'lines.0.refund' => true,
            'lines.1.status' => 'matched',
            'lines.1.transaction.id' => $refund->id,
            'lines.2.status' => 'matched',
            'lines.2.transaction.id' => $purchase->id,
        ]);
    }

    public function test_transfer_lines_link_the_side_waiting_make_it_or_stay_one_sided_and_undo_takes_them_away(): void
    {
        $waitingThere = $this->leg($this->savings, Transaction::IN, 500, '2026-12-09 08:00:00');
        // Already here, from an SMS: the statement's line is matched to it, never added again
        $alreadyHere = $this->leg($this->everyday, Transaction::OUT, 750, '2026-12-13 09:00:00');
        $before = $this->snapshot();

        $response = $this->preview('Everyday', [
            $this->line('2026-12-08', 500, 'TRANSFER TO 0042', ['transfer_to' => 'Rainy day']),
            $this->line('2026-12-10', 1200, 'CARD PAYMENT 5521', ['transfer_to' => 'Travel card']),
            $this->line('2026-12-11', 300, 'TRANSFER TO A FRIEND', ['transfer_to' => 'untracked']),
            $this->line('2026-12-12', 2000, 'FROM SAVINGS 0042', ['transfer_from' => 'Rainy day', 'note' => 'Back from savings']),
            $this->line('2026-12-13', 750, 'TRANSFER OUT', ['transfer_to' => 'Rainy day']),
        ])->assertOk()->assertStructuredContentPaths([
            'counts.new' => 4,
            'counts.matched' => 1,
            'ready_to_add' => 4,
            'lines.0.ready' => true,
            'lines.0.account' => 'Everyday',
            'lines.0.direction' => Transaction::OUT,
            'lines.0.transfer' => ['to' => 'Rainy day'],
            'lines.1.transfer' => ['to' => 'Travel card'],
            'lines.2.transfer' => ['to' => 'an account you don\'t track'],
            'lines.3.direction' => Transaction::IN,
            'lines.3.transfer' => ['from' => 'Rainy day'],
            'lines.4.status' => 'matched',
            'lines.4.transaction.id' => $alreadyHere->id,
            'lines.4.transaction.brand' => 'Transfer',
        ]);

        $apply = HisabiServer::tool(ApplyImport::class, ['preview_id' => $this->value($response, 'preview_id')])
            ->assertOk()
            ->assertStructuredContentPaths([
                'added.0.transaction.brand' => 'Transfer',
                'added.0.transaction.account' => 'Everyday',
                'added.0.transaction.transfer.to' => 'Rainy day',
                'added.0.transaction.transfer.other_leg_id' => $waitingThere->id,
                'added.1.transaction.transfer.label' => 'Card payment',
                'added.2.transaction.transfer.untracked' => true,
                'added.3.transaction.direction' => Transaction::IN,
                'added.3.transaction.transfer.from' => 'Rainy day',
                'added.3.transaction.note' => 'Back from savings',
                'change.summary' => 'Imported 4 transactions from a statement on Everyday',
            ]);

        $this->assertSame(4, Transfer::count());
        // The card's side and the savings' side were made; the side waiting on Rainy day was linked
        $made = Transaction::query()->where('kind', Transaction::TRANSFER)->whereNotIn('account_id', [$this->everyday->id])->orderBy('id')->get();
        $this->assertSame([$this->savings->id, $this->card->id, $this->savings->id], $made->pluck('account_id')->all());
        $this->assertSame([500.0, 1200.0, 2000.0], $made->pluck('amount')->all());
        $this->assertNull($alreadyHere->fresh()->linkedTransfer());
        // Never spending
        $this->assertSame(0, Transaction::query()->whereNotNull('brand_id')->count());

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($apply, 'change.group')])->assertOk();

        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($waitingThere->fresh()->linkedTransfer());
    }

    public function test_a_card_payment_and_a_transfer_of_the_same_amount_and_day_never_swap_which_leg_they_take(): void
    {
        // Already in Hisabi: 1,200 from Everyday to Rainy day on payday
        app(TransferService::class)->create($this->everyday->id, $this->savings->id, 1200, null, '2026-12-10 09:00:00');

        // Everyday's statement that day: the card payment, then the savings transfer, both 1,200 (B2: naming any
        // leg "same brand" for any transfer line let whichever came first in the statement take the other's leg)
        $preview = $this->preview('Everyday', [
            $this->line('2026-12-10', 1200, 'CARD PAYMENT 5521', ['transfer_to' => 'Travel card']),
            $this->line('2026-12-10', 1200, 'TRANSFER TO 0042', ['transfer_to' => 'Rainy day']),
        ])->assertOk()->assertStructuredContentPaths([
            'lines.0.status' => 'new',
            'lines.0.transfer' => ['to' => 'Travel card'],
            'lines.1.status' => 'matched',
        ]);

        HisabiServer::tool(ApplyImport::class, ['preview_id' => $this->value($preview, 'preview_id')])->assertOk();

        $flow = fn (Account $account) => (float) DB::table('transactions')->where('account_id', $account->id)->selectRaw('SUM(' . Ledger::FLOW . ') as t')->value('t');
        $this->assertSame(-2400.0, $flow($this->everyday));
        $this->assertSame(1200.0, $flow($this->savings), 'Rainy day must get the 1,200 once, not twice');
        $this->assertSame(1200.0, $flow($this->card), "Travel card must get its own payment");
    }

    public function test_a_transfer_and_a_card_payment_of_the_same_amount_and_day_never_swap_which_leg_they_take_in_the_other_order(): void
    {
        // Same as above, the statement's two lines the other way round: the fix must not be order-dependent
        app(TransferService::class)->create($this->everyday->id, $this->savings->id, 1200, null, '2026-12-10 09:00:00');

        $preview = $this->preview('Everyday', [
            $this->line('2026-12-10', 1200, 'TRANSFER TO 0042', ['transfer_to' => 'Rainy day']),
            $this->line('2026-12-10', 1200, 'CARD PAYMENT 5521', ['transfer_to' => 'Travel card']),
        ])->assertOk()->assertStructuredContentPaths([
            'lines.0.status' => 'matched',
            'lines.1.status' => 'new',
            'lines.1.transfer' => ['to' => 'Travel card'],
        ]);

        HisabiServer::tool(ApplyImport::class, ['preview_id' => $this->value($preview, 'preview_id')])->assertOk();

        $flow = fn (Account $account) => (float) DB::table('transactions')->where('account_id', $account->id)->selectRaw('SUM(' . Ledger::FLOW . ') as t')->value('t');
        $this->assertSame(-2400.0, $flow($this->everyday));
        $this->assertSame(1200.0, $flow($this->savings), 'Rainy day must get the 1,200 once, not twice');
        $this->assertSame(1200.0, $flow($this->card), 'Travel card must get its own payment');
    }

    public function test_a_transfer_line_is_never_matched_to_an_sms_purchase_of_the_same_amount_and_day(): void
    {
        // A purchase SMS whose card number no account has yet: on no account, never a leg
        $shop = Brand::factory()->create(['name' => 'Gadget Store', 'category_id' => Category::factory()->create(['name' => 'Shopping', 'type' => Category::EXPENSES])->id]);
        $purchase = $this->fromSms($this->transaction($shop, null, 1200, '2026-12-10 15:00:00'));

        // B2: a transfer line names no brand, which used to let it clean-match any SMS'd transaction of its own
        // amount and day — a purchase is never the other side of a transfer, so it must stay only a candidate
        $preview = $this->preview('Everyday', [$this->line('2026-12-10', 1200, 'CARD PAYMENT 5521', ['transfer_to' => 'Travel card'])])
            ->assertOk()
            ->assertStructuredContentPaths(['lines.0.status' => 'unclear', 'lines.0.candidates.0.id' => $purchase->id]);

        HisabiServer::tool(ApplyImport::class, ['preview_id' => $this->value($preview, 'preview_id')])
            ->assertOk()
            ->assertStructuredContentPath('nothing_added', 'Nothing was added.');

        $this->assertNull($purchase->fresh()->account_id);
        $this->assertSame(0, Transaction::query()->where('kind', Transaction::TRANSFER)->count());
    }

    public function test_a_transfer_line_names_an_account_hisabi_has_and_never_a_brand(): void
    {
        Account::factory()->create(['name' => 'Old current', 'closed_on' => '2026-06-30']);

        $this->preview('Everyday', [
            $this->line('2026-12-08', 500, 'TRANSFER TO 0042', ['transfer_to' => 'Nowhere']),
            $this->line('2026-12-08', 501, 'TRANSFER TO 0042', ['transfer_to' => 'Everyday']),
            $this->line('2026-12-08', 502, 'TRANSFER TO 0042', ['transfer_to' => 'Old current']),
        ])->assertOk()->assertStructuredContentPaths([
            'ready_to_add' => 0,
            'lines.0.ready' => false,
            'lines.1.ready' => false,
            'lines.2.ready' => false,
        ])
            ->assertStructuredContentPath('lines.0.problem', fn (string $problem) => str_contains($problem, 'No account matches "Nowhere".'))
            ->assertStructuredContentPath('lines.1.problem', fn (string $problem) => str_contains($problem, 'Everyday is the statement\'s own account'))
            ->assertStructuredContentPath('lines.2.problem', fn (string $problem) => str_contains($problem, 'Old current was closed on 2026-06-30'));

        foreach ([
            [['transfer_to' => 'Rainy day', 'brand' => 'Corner Shop'], 'Line 0: a transfer between accounts has no brand or category'],
            [['transfer_to' => 'Rainy day', 'transfer_from' => 'Travel card'], 'Line 0: give transfer_to or transfer_from, not both.'],
            [['transfer_to' => 'Rainy day', 'direction' => 'in'], 'Line 0: transfer_to is money out and transfer_from money in'],
            [['direction' => 'sideways'], 'Line 0: the direction is out, or in for a credit.'],
        ] as [$extra, $error]) {
            $this->preview('Everyday', [$this->line('2026-12-08', 500, 'TRANSFER TO 0042', $extra)])->assertHasErrors([$error]);
        }
    }

    public function test_a_side_whose_other_side_is_on_the_statements_account_stays_off_it(): void
    {
        // A card payment pasted before the paying account was known: its paying side is on no account
        $transfer = app(TransferService::class)->create($this->everyday->id, $this->card->id, 1200, null, '2026-12-10 09:00:00');
        $paying = Transaction::query()->findOrFail($transfer->out_transaction_id);
        $paying->update(['account_id' => null]);
        $this->fromSms($paying);

        $previewId = $this->value($this->preview('Travel card', [$this->line('2026-12-10', 1200, 'PAYMENT RECEIVED THANK YOU')])
            ->assertOk()
            ->assertStructuredContentPaths([
                'lines.0.status' => 'matched',
                'lines.0.transaction.id' => $paying->id,
                'lines.0.puts_on_account' => false,
            ])
            ->assertStructuredContentPath('lines.0.note', fn (string $note) => str_contains($note, 'stays on no account')), 'preview_id');

        HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])->assertOk()->assertStructuredContentPath('nothing_added', 'Nothing was added.');

        $this->assertNull($paying->fresh()->account_id);
        $this->assertNull($this->lastChange());
    }

    public function test_apply_refuses_once_the_statements_account_is_closed_or_deleted_since_the_preview(): void
    {
        $previewId = $this->value($this->preview('Rainy day', [$this->line('2026-12-06', 80, 'CORNER SHOP DXB')]), 'preview_id');
        $this->savings->update(['closed_on' => '2026-12-19']);

        HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])->assertHasErrors(['Rainy day was closed since the preview.']);

        $previewId = $this->value($this->preview('Travel card', [$this->line('2026-12-06', 80, 'CORNER SHOP DXB')]), 'preview_id');
        app(AccountService::class)->delete($this->card->id);

        HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])->assertHasErrors(['The statement\'s account has been deleted since the preview.']);
        $this->assertSame(0, Transaction::count());
    }

    public function test_matching_500_lines_on_an_account_takes_no_more_queries_than_matching_5(): void
    {
        $brands = collect(range(1, 30))->map(fn (int $i) => Brand::factory()->create([
            'name' => "Test Merchant {$i}",
            'category_id' => $this->cornerShop->category_id,
            'aliases' => ["TMERCH {$i} *"],
        ]));

        foreach (range(0, 199) as $i) {
            $transaction = $this->transaction($brands[$i % 30], [$this->everyday, null, $this->savings][$i % 3], 10 + $i, Carbon::parse('2026-10-01')->addDays($i % 60)->format('Y-m-d') . ' 12:00:00');

            if ($i % 2 === 0) {
                $this->fromSms($transaction);
            }
        }

        foreach (range(0, 19) as $i) {
            $this->leg([$this->everyday, $this->savings][$i % 2], [Transaction::OUT, Transaction::IN][$i % 2], 500 + $i, Carbon::parse('2026-10-05')->addDays($i)->format('Y-m-d') . ' 09:00:00');
        }

        $lines = collect(range(0, 499))->map(fn (int $i) => $this->line(
            Carbon::parse('2026-10-01')->addDays($i % 60)->format('Y-m-d'),
            10 + ($i % 220),
            'POS TMERCH ' . (($i % 35) + 1) . ' DUBAI',
            match (true) {
                $i % 9 === 0 => ['transfer_to' => ['Rainy day', 'Travel card', 'untracked'][$i % 3]],
                $i % 11 === 0 => ['transfer_from' => 'Rainy day'],
                $i % 5 === 0 => ['direction' => 'in'],
                $i % 7 === 0 => ['brand' => 'Fresh Mart ' . $i],
                default => [],
            },
        ))->all();

        $few = $this->queriesFor(array_slice($lines, 0, 5));
        $many = $this->queriesFor($lines);

        $this->assertSame($few, $many);
        // One more than before B2: each leg's transfer state (waiting, one-sided or linked), one query, run once
        // the window holds a leg at all, so this stays flat whether 5 or 500 lines are being matched
        $this->assertLessThanOrEqual(7, $many);
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function preview(string $account, array $lines): TestResponse
    {
        return HisabiServer::tool(PreviewImport::class, ['account' => $account, 'lines' => $lines]);
    }

    /**
     * @return array<string, mixed>
     */
    private function line(string $date, float $amount, string $description, array $extra = []): array
    {
        return ['date' => $date, 'amount' => $amount, 'description' => $description, ...$extra];
    }

    // How many queries one preview of $lines on Everyday runs, the brand list read afresh as in a new request
    private function queriesFor(array $lines): int
    {
        app(BrandMatcher::class)->forget();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->preview('Everyday', $lines)->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    // Read from an SMS, as a synced or pasted message leaves it; $template, the template it was read with
    private function fromSms(Transaction $transaction, ?string $template = null): Transaction
    {
        Sms::factory()->create([
            'body' => "AED {$transaction->amount} at " . ($transaction->brand?->name ?? 'a transfer'),
            'transaction_id' => $transaction->id,
            'meta' => $template ? ['body' => $template, 'data' => []] : null,
        ]);

        return $transaction;
    }

    private function transaction(Brand $brand, ?Account $account, float $amount, string $at): Transaction
    {
        return Transaction::query()->create([
            'brand_id' => $brand->id,
            'account_id' => $account?->id,
            'amount' => $amount,
            'direction' => Transaction::OUT,
            'created_at' => $at,
        ]);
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
}
