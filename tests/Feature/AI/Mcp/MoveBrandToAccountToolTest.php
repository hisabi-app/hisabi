<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\Account\Models\Account;
use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\MoveBrandToAccount;
use App\Domains\AI\Mcp\Tools\SettleTransfer;
use App\Domains\AI\Mcp\Tools\UndoChange;
use App\Domains\AI\Mcp\Tools\UnlinkTransfer;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Goal\Models\Goal;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * move_brand_to_account: a savings or investment brand's history becomes transfers on an account, previewed with
 * counts first and undone whole: every transaction it changed back as it was, every side and transfer it made gone.
 * Invented accounts, brands and amounts.
 */
class MoveBrandToAccountToolTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Account $everyday;
    private Account $rainy;
    private Brand $carFund;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->connect('Claude');

        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT, 'currency' => 'AED']);
        $this->rainy = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS, 'currency' => 'AED']);
        $this->carFund = Brand::factory()->create([
            'name' => 'Car Fund',
            'category_id' => Category::factory()->create(['name' => 'Saving', 'type' => Category::SAVINGS])->id,
        ]);

        // Put aside by hand, taken back, and put aside read on Everyday
        $this->add($this->carFund, 1000, '2026-11-03 09:00:00');
        $this->add($this->carFund, -400, '2026-12-10 09:00:00');
        $this->add($this->carFund, 700, '2026-12-05 08:30:00', $this->everyday);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_preview_changes_nothing_and_says_what_would_move(): void
    {
        $before = $this->snapshot();

        HisabiServer::tool(MoveBrandToAccount::class, ['brand' => 'Car Fund', 'account' => 'Rainy day', 'other' => 'untracked', 'preview' => true])
            ->assertOk()
            ->assertStructuredContentPaths([
                'preview' => true,
                'brand.name' => 'Car Fund',
                'account' => 'Rainy day',
                'other' => 'an account you don\'t track',
                'would_move.transactions' => 3,
                'would_move.into_account' => ['count' => 2, 'total' => 1700],
                'would_move.out_of_account' => ['count' => 1, 'total' => 400],
                'would_move.first_day' => '2026-11-03',
                'would_move.last_day' => '2026-12-10',
                'would_move.already_on_other_accounts' => 1,
                'currency' => 'AED',
            ]);

        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
    }

    public function test_it_moves_them_and_undo_puts_every_row_back_exactly(): void
    {
        $before = $this->snapshot();

        $response = HisabiServer::tool(MoveBrandToAccount::class, ['id' => $this->carFund->id, 'account' => (string) $this->rainy->id, 'other' => 'untracked'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'moved.transactions' => 3,
                'made' => 1,
                'linked' => 0,
                'account.name' => 'Rainy day',
                'account.balance' => 1300,
                'change.summary' => 'Moved 3 Car Fund transactions into Rainy day as transfers',
            ]);

        $this->assertSame(0, Transaction::query()->where('brand_id', $this->carFund->id)->count());
        $this->assertSame(3, Transfer::query()->count());
        $this->assertSame('Moved 3 Car Fund transactions into Rainy day as transfers', $this->lastChange()->description);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_from_an_account_undo_leaves_what_was_waiting_waiting_and_gives_a_taken_line_its_brand_back(): void
    {
        $waiting = Transaction::query()->create(['amount' => 1000, 'created_at' => '2026-11-04 07:00:00', 'account_id' => $this->everyday->id, 'direction' => Transaction::OUT, 'kind' => Transaction::TRANSFER]);
        $bankLine = Brand::factory()->create(['name' => 'FAB TRF 4471', 'category_id' => null]);
        $credit = $this->add($bankLine, 400, '2026-12-11 09:00:00', $this->everyday, Transaction::IN);
        $before = $this->snapshot();

        $response = HisabiServer::tool(MoveBrandToAccount::class, ['brand' => 'Car Fund', 'account' => 'Rainy day', 'other' => 'Everyday'])
            ->assertOk()
            ->assertStructuredContentPaths(['linked' => 2, 'made' => 1, 'other' => 'Everyday']);

        $this->assertNotNull(Transfer::query()->where('out_transaction_id', $waiting->id)->first());
        $this->assertSame(Transaction::TRANSFER, $credit->fresh()->kind);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_undo_is_refused_once_a_moved_one_was_unlinked_or_linked_since(): void
    {
        $response = HisabiServer::tool(MoveBrandToAccount::class, ['brand' => 'Car Fund', 'account' => 'Rainy day', 'other' => 'waiting'])->assertOk();
        $group = $this->value($response, 'change.group');
        $first = Transaction::query()->where('amount', 1000)->where('account_id', $this->rainy->id)->sole();

        // Something else said where the first one came from since
        HisabiServer::tool(SettleTransfer::class, ['transaction_id' => $first->id, 'account' => 'Everyday'])->assertOk();

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertHasErrors(["Transaction {$first->id} is part of a transfer made since."]);
        $this->assertSame(Transaction::TRANSFER, $first->fresh()->kind);

        // And once that's undone, a moved one unlinked since changed it
        HisabiServer::tool(UndoChange::class, ['group' => $this->lastChange()->getProperty('group')])->assertOk();
        $onEveryday = Transfer::query()->whereNotNull('out_transaction_id')->whereNotNull('in_transaction_id')->sole();
        HisabiServer::tool(UnlinkTransfer::class, ['id' => $onEveryday->id])->assertOk();

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertHasErrors(['has been changed since.']);
    }

    public function test_unlink_transfer_of_a_moved_row_then_undo_change_matches_the_snapshot(): void
    {
        $before = $this->snapshot();

        $moveGroup = $this->value(
            HisabiServer::tool(MoveBrandToAccount::class, ['brand' => 'Car Fund', 'account' => 'Rainy day', 'other' => 'untracked'])->assertOk(),
            'change.group'
        );
        $leg = Transaction::query()->where('amount', 1000)->where('account_id', $this->rainy->id)->sole();
        $transfer = $leg->linkedTransfer();

        $unlinkGroup = $this->value(HisabiServer::tool(UnlinkTransfer::class, ['id' => $transfer->id])->assertOk(), 'change.group');
        // Back on no account, exactly as it was: +1,000, direction out, at Car Fund
        $this->assertSame([Transaction::STANDARD, $this->carFund->id, null], [$leg->fresh()->kind, $leg->fresh()->brand_id, $leg->fresh()->account_id]);

        HisabiServer::tool(UndoChange::class, ['group' => $unlinkGroup])->assertOk();
        $this->assertSame(Transaction::TRANSFER, $leg->fresh()->kind);

        HisabiServer::tool(UndoChange::class, ['group' => $moveGroup])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_undo_of_a_move_that_switched_a_goal_matches_the_snapshot(): void
    {
        $goal = Goal::factory()->create(['name' => 'Rainy fund', 'amount' => 10000, 'starts_on' => '2026-01-01', 'due_on' => '2027-12-31']);
        $goal->categories()->attach($this->carFund->category_id);
        $before = $this->snapshot();

        $group = $this->value(
            HisabiServer::tool(MoveBrandToAccount::class, ['brand' => 'Car Fund', 'account' => 'Rainy day', 'other' => 'untracked'])
                ->assertOk()
                ->assertStructuredContentPaths(['goals.0' => 'Rainy fund tracks Rainy day from now on.']),
            'change.group'
        );

        // It held Car Fund's history alone, so it switched to tracking Rainy day instead
        $this->assertSame(0, $goal->categories()->count());
        $this->assertSame([$this->rainy->id], $goal->accounts()->pluck('accounts.id')->all());

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_it_refuses_what_isnt_a_savings_brand_and_an_unclear_other_side(): void
    {
        $shop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES])->id]);
        $this->add($shop, 50, '2026-12-01 09:00:00');

        HisabiServer::tool(MoveBrandToAccount::class, ['brand' => 'Corner Shop', 'account' => 'Rainy day', 'other' => 'untracked'])
            ->assertHasErrors(["Only a savings or investment brand's transactions move into an account"]);
        HisabiServer::tool(MoveBrandToAccount::class, ['brand' => 'Car Fund', 'account' => 'Rainy day', 'other' => 'Rainy day'])
            ->assertHasErrors(['Rainy day is the account they move into.']);
        HisabiServer::tool(MoveBrandToAccount::class, ['brand' => 'Car Fund', 'account' => 'Rainy day', 'other' => 'Somewhere'])
            ->assertHasErrors(['No account matches "Somewhere".']);
        HisabiServer::tool(MoveBrandToAccount::class, ['brand' => 'Car Fund', 'account' => 'Rainy day'])
            ->assertHasErrors(['Say where the money came from']);

        $this->assertSame(3, Transaction::query()->where('brand_id', $this->carFund->id)->count());
        $this->assertNull($this->lastChange());
    }

    private function add(Brand $brand, float $amount, string $at, ?Account $account = null, string $direction = Transaction::OUT): Transaction
    {
        return Transaction::query()->create([
            'amount' => $amount,
            'brand_id' => $brand->id,
            'created_at' => $at,
            'account_id' => $account?->id,
            'direction' => $direction,
        ]);
    }
}
