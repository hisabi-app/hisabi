<?php

namespace Tests\Feature\Savings;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Goal\Models\Goal;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Domains\Transfer\Models\Transfer;
use App\Domains\Transfer\Models\TransferDismissal;
use App\Domains\Transfer\Services\TransferMatcher;
use App\Domains\Transfer\Services\TransferService;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A savings or investment brand's history becomes transfers on an account: each transaction a leg there (in for a
 * positive amount, out for a negative one), its other side waiting, untracked, or on another account; one already
 * on another account keeps its side there. Spending and income never change; the account's balance moves by the
 * net. Invented accounts, brands and amounts.
 */
class MoveBrandToAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Account $everyday;
    private Account $rainy;
    private Brand $carFund;
    private Brand $shop;
    private Brand $employer;
    private Category $saving;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->user = User::factory()->create();
        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT, 'currency' => 'AED']);
        $this->rainy = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS, 'currency' => 'AED']);

        $this->saving = Category::factory()->create(['name' => 'Saving', 'type' => Category::SAVINGS]);
        $this->carFund = Brand::factory()->create(['name' => 'Car Fund', 'category_id' => $this->saving->id]);
        $this->shop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES])->id]);
        $this->employer = Brand::factory()->create(['name' => 'Acme Payroll', 'category_id' => Category::factory()->create(['name' => 'Pay', 'type' => Category::INCOME])->id]);

        // Pay and a purchase on Everyday, which the move never touches
        $this->add($this->employer, 9000, '2026-11-01 09:00:00', $this->everyday, Transaction::IN);
        $this->add($this->shop, 1000, '2026-11-04 12:00:00', $this->everyday);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_preview_counts_what_would_move_into_and_out_of_the_account(): void
    {
        $this->history();

        $this->actingAs($this->user)
            ->getJson("/api/v1/brands/{$this->carFund->id}/move-to-account/preview?account_id={$this->rainy->id}&other=untracked")
            ->assertOk()
            ->assertExactJson([
                'count' => 4,
                'into' => ['count' => 3, 'total' => 3200],
                'out_of' => ['count' => 1, 'total' => 400],
                'earliest' => '2026-11-03',
                'latest' => '2026-12-10',
                'already_on_accounts' => 1,
                'goals' => [],
            ]);

        // Nothing changed
        $this->assertSame(4, Transaction::query()->where('brand_id', $this->carFund->id)->count());
        $this->assertSame(0, Transfer::query()->count());
    }

    public function test_untracked_makes_one_sided_transfers_and_only_the_savings_balance_moves(): void
    {
        [$first, $second, $back, $onEveryday] = $this->history();
        $ledger = app(Ledger::class);
        $spending = $ledger->spending();
        $income = $ledger->total(Category::INCOME);
        $everyday = $this->balanceOf($this->everyday);

        $this->actingAs($this->user)
            ->postJson("/api/v1/brands/{$this->carFund->id}/move-to-account", ['account_id' => $this->rainy->id, 'other' => 'untracked'])
            ->assertOk()
            ->assertJsonPath('moved', 4)
            ->assertJsonPath('account.id', $this->rainy->id)
            ->assertJsonPath('account.balance', 2800);

        // Put aside: in on Rainy day; taken back: out, positive
        $this->assertLeg($first, $this->rainy, Transaction::IN, 1000);
        $this->assertLeg($second, $this->rainy, Transaction::IN, 1500);
        $this->assertLeg($back, $this->rainy, Transaction::OUT, 400);

        foreach ([[$first, 'in'], [$second, 'in'], [$back, 'out']] as [$leg, $side]) {
            $transfer = Transfer::query()->where("{$side}_transaction_id", $leg->id)->sole();
            $this->assertNull($transfer->{($side === 'in' ? 'out' : 'in') . '_transaction_id'}, 'one-sided');
            $this->assertSame($this->carFund->id, (int) $transfer->{"{$side}_brand_id"});
        }

        // Already on Everyday: it stays there as Everyday's side, and the other side is made on Rainy day
        $this->assertLeg($onEveryday, $this->everyday, Transaction::OUT, 700);
        $transfer = Transfer::query()->where('out_transaction_id', $onEveryday->id)->sole();
        $made = Transaction::query()->findOrFail($transfer->in_transaction_id);
        $this->assertSame([$this->rainy->id, Transaction::IN, 700.0, '2026-12-05 08:30:00', Transaction::TRANSFER, null], [
            $made->account_id, $made->direction, $made->amount, $made->created_at->format('Y-m-d H:i:s'), $made->kind, $made->brand_id,
        ]);
        $this->assertSame($this->carFund->id, (int) $transfer->out_brand_id);
        $this->assertNull($transfer->in_brand_id);

        // Spending and income don't change; Rainy day rises by the net, Everyday stays as it was
        $this->assertEquals($spending, $ledger->spending());
        $this->assertEquals($income, $ledger->total(Category::INCOME));
        $this->assertSame(0, Transaction::query()->where('brand_id', $this->carFund->id)->count());
        $this->assertEquals(2800, $this->balanceOf($this->rainy));
        $this->assertEquals($everyday, $this->balanceOf($this->everyday));

        // Base amounts follow the legs (positive, in the main currency)
        $this->assertEquals(400, Transaction::query()->findOrFail($back->id)->base_amount);
        $this->assertEquals(700, $made->base_amount);
    }

    public function test_waiting_leaves_the_legs_waiting_for_where_it_came_from(): void
    {
        [$first, $second, $back, $onEveryday] = $this->history();

        $this->actingAs($this->user)
            ->postJson("/api/v1/brands/{$this->carFund->id}/move-to-account", ['account_id' => $this->rainy->id, 'other' => 'waiting'])
            ->assertOk()
            ->assertJsonPath('moved', 4);

        $waiting = app(TransferMatcher::class)->waiting(Transaction::query())->orderBy('id')->pluck('id')->all();
        $this->assertSame([$first->id, $second->id, $back->id], $waiting);

        // The one already on Everyday still has its side made on Rainy day
        $this->assertSame(1, Transfer::query()->count());
        $this->assertSame($onEveryday->id, (int) Transfer::sole()->out_transaction_id);
        $this->assertEquals(2800, $this->balanceOf($this->rainy));

        // Older than 4 days, so Needs you asks where each came from
        $this->assertSame(3, app(TransferMatcher::class)->waitingLegs()['count']);
    }

    public function test_from_an_account_links_the_one_side_that_fits_and_makes_the_rest(): void
    {
        [$first, $second, $back] = $this->history();

        // Already in Hisabi on Everyday: a leg waiting for the second, and the bank's line for the money taken back,
        // at a brand without a category. The 1,000 purchase on 4 Nov has a category, so it's never taken
        $waiting = Transaction::query()->create(['amount' => 1500, 'brand_id' => null, 'created_at' => '2026-12-04 07:00:00', 'account_id' => $this->everyday->id, 'direction' => Transaction::OUT, 'kind' => Transaction::TRANSFER]);
        $bankLine = Brand::factory()->create(['name' => 'FAB TRF 4471', 'category_id' => null]);
        $credit = $this->add($bankLine, 400, '2026-12-11 09:00:00', $this->everyday, Transaction::IN);
        $everyday = $this->balanceOf($this->everyday);
        $spending = app(Ledger::class)->spending();

        $this->actingAs($this->user)
            ->postJson("/api/v1/brands/{$this->carFund->id}/move-to-account", ['account_id' => $this->rainy->id, 'other' => $this->everyday->id])
            ->assertOk()
            ->assertJsonPath('moved', 4);

        // The second linked to the leg waiting there
        $this->assertSame([$waiting->id, $second->id], $this->sides($second));

        // The money taken back linked to the bank's line, which becomes Everyday's side, its brand kept
        $transfer = Transfer::query()->where('out_transaction_id', $back->id)->sole();
        $this->assertSame($credit->id, (int) $transfer->in_transaction_id);
        $this->assertSame($bankLine->id, (int) $transfer->in_brand_id);
        $this->assertLeg($credit, $this->everyday, Transaction::IN, 400);

        // Nothing fit the first: its side is made on Everyday, the purchase left alone
        $transfer = Transfer::query()->where('in_transaction_id', $first->id)->sole();
        $made = Transaction::query()->findOrFail($transfer->out_transaction_id);
        $this->assertSame([$this->everyday->id, Transaction::OUT, 1000.0, '2026-11-03 09:00:00'], [$made->account_id, $made->direction, $made->amount, $made->created_at->format('Y-m-d H:i:s')]);
        $this->assertSame(Transaction::STANDARD, Transaction::query()->where('brand_id', $this->shop->id)->sole()->kind);

        // Everyday loses only the money the made side says left it
        $this->assertEquals($everyday - 1000, $this->balanceOf($this->everyday));
        $this->assertEquals($spending, app(Ledger::class)->spending());
    }

    public function test_from_an_account_takes_nothing_when_two_could_fit_or_the_pair_was_dismissed(): void
    {
        $saved = $this->add($this->carFund, 500, '2026-12-01 09:00:00');
        $one = Transaction::query()->create(['amount' => 500, 'created_at' => '2026-11-30 09:00:00', 'account_id' => $this->everyday->id, 'direction' => Transaction::OUT, 'kind' => Transaction::TRANSFER]);
        $two = Transaction::query()->create(['amount' => 500, 'created_at' => '2026-12-02 09:00:00', 'account_id' => $this->everyday->id, 'direction' => Transaction::OUT, 'kind' => Transaction::TRANSFER]);
        $alone = $this->add($this->carFund, 800, '2026-12-08 09:00:00');
        $dismissed = Transaction::query()->create(['amount' => 800, 'created_at' => '2026-12-08 09:00:00', 'account_id' => $this->everyday->id, 'direction' => Transaction::OUT, 'kind' => Transaction::TRANSFER]);
        TransferDismissal::query()->create(['out_transaction_id' => $dismissed->id, 'in_transaction_id' => $alone->id]);

        DB::transaction(fn () => app(TransferService::class)->moveBrand($this->carFund->id, $this->rainy->id, $this->everyday->id));

        $this->assertNotContains($one->id, $this->sides($saved));
        $this->assertNotContains($two->id, $this->sides($saved));
        $this->assertNotContains($dismissed->id, $this->sides($alone));
        $this->assertSame(3, app(TransferMatcher::class)->waiting(Transaction::query())->count());
    }

    public function test_one_on_the_account_itself_keeps_the_banks_direction_and_a_hand_made_one_its_sign(): void
    {
        // A withdrawal the bank's SMS read on Rainy day, stored positive at the brand; and one added by hand there
        $withdrawal = $this->add($this->carFund, 300, '2026-12-06 10:00:00', $this->rainy, Transaction::OUT);
        Sms::factory()->create(['body' => 'invented', 'transaction_id' => $withdrawal->id]);
        $byHand = $this->add($this->carFund, 250, '2026-12-07 10:00:00', $this->rainy, Transaction::OUT);

        DB::transaction(fn () => app(TransferService::class)->moveBrand($this->carFund->id, $this->rainy->id, 'untracked'));

        $this->assertLeg($withdrawal, $this->rainy, Transaction::OUT, 300);
        $this->assertLeg($byHand, $this->rainy, Transaction::IN, 250);
    }

    public function test_unlink_gives_the_row_back_exactly_as_it_was(): void
    {
        [$first, , $back, $onEveryday] = $this->history();
        $november = [Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30')->endOfDay()];
        $putAsideBefore = app(Ledger::class)->putAside(Category::SAVINGS, $november);

        DB::transaction(fn () => app(TransferService::class)->moveBrand($this->carFund->id, $this->rainy->id, 'untracked'));

        foreach ([$first, $back, $onEveryday] as $leg) {
            $transfer = Transfer::query()->where('out_transaction_id', $leg->id)->orWhere('in_transaction_id', $leg->id)->sole();
            $this->actingAs($this->user)->postJson("/api/v1/transfers/{$transfer->id}/unlink")->assertOk();
        }

        // Back on no account, at Car Fund, exactly as it was: +1,000, direction out, not a refund
        $first->refresh();
        $this->assertSame([Transaction::STANDARD, $this->carFund->id, null, 1000.0, Transaction::OUT], [$first->kind, $first->brand_id, $first->account_id, $first->amount, $first->direction]);
        $this->assertFalse($first->movesIn());

        // The one taken back round-trips too: still -400, direction out
        $back->refresh();
        $this->assertSame([Transaction::STANDARD, $this->carFund->id, null, -400.0, Transaction::OUT], [$back->kind, $back->brand_id, $back->account_id, $back->amount, $back->direction]);

        // It never really left Everyday (on_other kept it there the whole time), so it's unchanged
        $onEveryday->refresh();
        $this->assertSame([Transaction::STANDARD, $this->carFund->id, $this->everyday->id, 700.0, Transaction::OUT], [$onEveryday->kind, $onEveryday->brand_id, $onEveryday->account_id, $onEveryday->amount, $onEveryday->direction]);

        // Put aside for the first one's own month is back to what it was before any of this happened
        $this->assertEquals($putAsideBefore, app(Ledger::class)->putAside(Category::SAVINGS, $november));
    }

    public function test_a_goal_over_saving_alone_keeps_its_progress_after_the_move(): void
    {
        $this->history();
        $goal = Goal::factory()->create(['name' => 'Rainy fund', 'amount' => 10000, 'starts_on' => '2026-01-01', 'due_on' => '2027-12-31']);
        $goal->categories()->attach($this->saving->id);

        $before = $this->actingAs($this->user)->getJson('/api/v1/goals')->assertOk()->json('data.0');

        $this->actingAs($this->user)
            ->postJson("/api/v1/brands/{$this->carFund->id}/move-to-account", ['account_id' => $this->rainy->id, 'other' => 'untracked'])
            ->assertOk();

        $after = $this->actingAs($this->user)->getJson('/api/v1/goals')->assertOk()->json('data.0');

        // It held Car Fund's history alone, so once that's gone it tracks Rainy day instead, picking up right where it left off
        $this->assertSame([], $after['categories']);
        $this->assertSame([$this->rainy->id], array_column($after['accounts'], 'id'));
        $this->assertEquals($before['progress'], $after['progress']);
        $this->assertSame($before['status'], $after['status']);
        $this->assertSame(0, Goal::find($goal->id)->categories()->count());
    }

    public function test_a_goal_over_saving_and_another_category_stays_over_categories_and_is_named_less(): void
    {
        $this->history();
        $goal = Goal::factory()->create(['name' => 'Big goal', 'amount' => 10000, 'starts_on' => '2026-01-01', 'due_on' => '2027-12-31']);
        $goal->categories()->attach([$this->saving->id, $this->shop->category_id]);

        // Groceries still holds Corner Shop's own transaction, so the goal would count less without Saving
        $this->actingAs($this->user)
            ->getJson("/api/v1/brands/{$this->carFund->id}/move-to-account/preview?account_id={$this->rainy->id}&other=untracked")
            ->assertOk()
            ->assertJsonPath('goals.0.id', $goal->id)
            ->assertJsonPath('goals.0.name', 'Big goal')
            ->assertJsonPath('goals.0.becomes', 'less');

        $this->actingAs($this->user)
            ->postJson("/api/v1/brands/{$this->carFund->id}/move-to-account", ['account_id' => $this->rainy->id, 'other' => 'untracked'])
            ->assertOk();

        $after = $this->actingAs($this->user)->getJson('/api/v1/goals')->assertOk()->json('data.0');
        $this->assertCount(2, $after['categories']);
        $this->assertSame([], $after['accounts']);
    }

    public function test_an_account_in_another_currency_takes_each_amount_at_its_days_rate(): void
    {
        $fund = Account::factory()->create(['name' => 'Index fund', 'kind' => Account::INVESTMENT, 'currency' => 'USD']);
        $investing = Brand::factory()->create(['name' => 'Broker Deposits', 'category_id' => Category::factory()->create(['name' => 'Investing', 'type' => Category::INVESTMENT])->id]);
        $deposit = $this->add($investing, 3672.5, '2026-12-01 09:00:00');

        $this->actingAs($this->user)
            ->getJson("/api/v1/brands/{$investing->id}/move-to-account/preview?account_id={$fund->id}&other=untracked")
            ->assertOk()
            ->assertJsonPath('into.total', 3672.5);

        $this->actingAs($this->user)
            ->postJson("/api/v1/brands/{$investing->id}/move-to-account", ['account_id' => $fund->id, 'other' => 'untracked'])
            ->assertOk();

        // AED is pegged to the dollar: 3,672.50 AED is 1,000 USD, still 3,672.50 in the main currency
        $this->assertLeg($deposit, $fund, Transaction::IN, 1000);
        $this->assertEquals(3672.5, $deposit->fresh()->base_amount);
    }

    public function test_it_refuses_a_brand_that_isnt_savings_or_investment_and_a_closed_or_same_account(): void
    {
        $this->history();
        $closed = Account::factory()->create(['name' => 'Old savings', 'kind' => Account::SAVINGS, 'closed_on' => '2026-06-30']);

        $this->actingAs($this->user)
            ->postJson("/api/v1/brands/{$this->shop->id}/move-to-account", ['account_id' => $this->rainy->id, 'other' => 'untracked'])
            ->assertStatus(422)->assertJsonValidationErrors('brand');

        $this->actingAs($this->user)
            ->postJson("/api/v1/brands/{$this->carFund->id}/move-to-account", ['account_id' => $closed->id, 'other' => 'untracked'])
            ->assertStatus(422)->assertJsonValidationErrors('account_id');

        $this->actingAs($this->user)
            ->postJson("/api/v1/brands/{$this->carFund->id}/move-to-account", ['account_id' => $this->rainy->id, 'other' => $this->rainy->id])
            ->assertStatus(422)->assertJsonValidationErrors('other');

        $this->actingAs($this->user)
            ->postJson("/api/v1/brands/{$this->carFund->id}/move-to-account", ['account_id' => $this->rainy->id, 'other' => 'somewhere'])
            ->assertStatus(422)->assertJsonValidationErrors('other');

        $this->actingAs($this->user)
            ->postJson("/api/v1/brands/{$this->carFund->id}/move-to-account", ['account_id' => $this->rainy->id])
            ->assertStatus(422)->assertJsonValidationErrors('other');

        $this->assertSame(4, Transaction::query()->where('brand_id', $this->carFund->id)->count());
    }

    public function test_it_requires_authentication(): void
    {
        $this->getJson("/api/v1/brands/{$this->carFund->id}/move-to-account/preview?account_id={$this->rainy->id}")->assertStatus(401);
        $this->postJson("/api/v1/brands/{$this->carFund->id}/move-to-account", ['account_id' => $this->rainy->id, 'other' => 'untracked'])->assertStatus(401);
    }

    public function test_a_long_history_takes_a_fixed_number_of_queries_a_chunk_and_one_insert_per_side_made(): void
    {
        $queries = function (int $count, string|int $other): int {
            DB::table('transfers')->delete();
            DB::table('transactions')->where('kind', Transaction::TRANSFER)->delete();
            foreach (range(1, $count) as $i) {
                $this->add($this->carFund, 100 + $i, Carbon::parse('2025-01-01')->addDays($i * 9)->format('Y-m-d') . ' 09:00:00');
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            DB::transaction(fn () => app(TransferService::class)->moveBrand($this->carFund->id, $this->rainy->id, $other));
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->assertSame($queries(10, 'untracked'), $queries(40, 'untracked'));
        $this->assertSame($queries(10, 'waiting'), $queries(40, 'waiting'));
        // From Everyday, each side is made there with one INSERT
        $this->assertSame($queries(10, $this->everyday->id) + 30, $queries(40, $this->everyday->id));
    }

    /**
     * Car Fund's history: 1,000 and 1,500 put aside and 400 taken back, added by hand on no account, and 700 put aside
     * read on Everyday.
     *
     * @return array<int, Transaction>
     */
    private function history(): array
    {
        return [
            $this->add($this->carFund, 1000, '2026-11-03 09:00:00'),
            $this->add($this->carFund, 1500, '2026-12-03 09:00:00'),
            $this->add($this->carFund, -400, '2026-12-10 09:00:00'),
            $this->add($this->carFund, 700, '2026-12-05 08:30:00', $this->everyday),
        ];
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

    private function assertLeg(Transaction $transaction, Account $account, string $direction, float $amount): void
    {
        $transaction = $transaction->fresh();

        $this->assertSame(
            [Transaction::TRANSFER, null, $account->id, $direction, $amount],
            [$transaction->kind, $transaction->brand_id, $transaction->account_id, $transaction->direction, $transaction->amount],
        );
    }

    // [out, in] of the transfer a leg is on, or [] while it waits
    private function sides(Transaction $leg): array
    {
        $transfer = Transfer::query()->where('out_transaction_id', $leg->id)->orWhere('in_transaction_id', $leg->id)->first();

        return $transfer ? [(int) $transfer->out_transaction_id, (int) $transfer->in_transaction_id] : [];
    }

    private function balanceOf(Account $account): float
    {
        return app(Ledger::class)->withBalances(Account::query()->whereKey($account->id))->first()->balance();
    }
}
