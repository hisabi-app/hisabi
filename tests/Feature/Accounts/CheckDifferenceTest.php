<?php

namespace Tests\Feature\Accounts;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Account\Services\AccountService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Home\Services\HomeService;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Add the difference" writes at the start of the check's day (THE PLACEMENT RULE always counts that before the
 * check itself), refuses a posted `difference` that's gone stale, and rolls back when writing it didn't settle
 * the gap after all; an account's status stops saying "matches" once its last check is old enough that Needs you
 * itself has stopped asking about it (B8). Made-up accounts and amounts.
 */
class CheckDifferenceTest extends TestCase
{
    use RefreshDatabase;

    private Account $everyday;
    private Brand $shop;
    private Brand $salary;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 18:00:00');

        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]);
        $this->shop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => Category::factory()->create(['type' => Category::EXPENSES])->id]);
        $this->salary = Brand::factory()->create(['name' => 'Payroll', 'category_id' => Category::factory()->create(['type' => Category::INCOME])->id]);
        // Where it starts: 1,000 at the end of 1 Dec
        $this->typed($this->everyday, 1000, '2026-12-01 23:59:59');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // B2: an SMS without a time sits at the end of its day; the write still has to land before it, so it sits
    // at the very start of that day instead, where nothing can ever be later than it
    public function test_the_difference_on_a_midnight_check_settles_at_the_banks_own_word(): void
    {
        $check = $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 00:00:00'), 876.6);

        $this->actingAs(User::factory()->create())
            ->postJson("/api/v1/balance-checks/{$check->id}/difference", ['difference' => -23.4])
            ->assertCreated()
            ->assertJsonPath('account.shown', 876.6);

        $this->assertSame(876.6, app(AccountService::class)->find($this->everyday->id)->balance());
        $this->assertSame('matches', $this->days()[1]['state']);
    }

    // Three checks with no time on one day, the middle one marked right: the whole day reads accepted (not off),
    // whatever its last check says, so there's nothing for "Add the difference" to add
    public function test_a_day_already_marked_right_has_nothing_left_to_add(): void
    {
        $first = $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 00:00:00'), 900);
        $second = $this->smsCheck($this->spend($this->everyday, 50, '2026-12-03 00:00:00'), 840);
        $this->actingAs($user = User::factory()->create())->postJson("/api/v1/balance-checks/{$second->id}/accept")->assertOk();
        $third = $this->smsCheck($this->spend($this->everyday, 20, '2026-12-03 00:00:00'), 800);

        $this->assertSame('accepted', $this->days()[1]['state']);

        $before = Transaction::query()->count();
        $this->actingAs($user)
            ->postJson("/api/v1/balance-checks/{$third->id}/difference", ['difference' => -30])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['check']);

        $this->assertSame($before, Transaction::query()->count());
        $this->assertNull($first->fresh()->accepted_at);
        $this->assertNotNull($second->fresh()->accepted_at);
    }

    // The posted `difference` is the screen's own word, not a fresh read: a stale one (the balances moved since
    // the screen was drawn) writes nothing
    public function test_a_stale_difference_is_refused_and_writes_nothing(): void
    {
        $check = $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:00'), 876.6);
        $before = Transaction::query()->count();

        $this->actingAs(User::factory()->create())
            ->postJson("/api/v1/balance-checks/{$check->id}/difference", ['difference' => -999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['difference']);

        $this->assertSame($before, Transaction::query()->count());
        $this->assertSame('off', $this->days()[1]['state']);
    }

    // A salary SMS that gives only the day, read by the phone after a 09:12 purchase that same day: it sits after
    // that purchase (THE PLACEMENT RULE), so 3 Dec itself matches and only 5 Dec's real gap is left to add
    public function test_add_the_difference_uses_the_same_base_the_screen_read(): void
    {
        $this->smsCheck($this->income($this->everyday, 5000, '2026-12-03 00:00:00'), 5900);
        $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 09:12:00'), 900);
        $five = $this->smsCheck($this->spend($this->everyday, 50, '2026-12-05 10:00:00'), 5830);

        // 3 Dec matches once the salary sits after the purchase; only 5 Dec's real 20 is missing
        $this->assertSame('matches', $this->days()[1]['state']);
        $this->assertSame('off', $this->days()[2]['state']);

        $needsYou = app(HomeService::class)->getNeedsYou(collect())['off_by'];
        $this->assertSame(1, $needsYou['count']);
        $this->assertSame(-20.0, $needsYou['items'][0]['difference']);

        $response = $this->actingAs(User::factory()->create())
            ->postJson("/api/v1/balance-checks/{$five->id}/difference", ['difference' => -20])
            ->assertCreated()
            ->assertJsonPath('transaction.amount', 20)
            ->assertJsonPath('transaction.direction', 'out');

        $this->assertSame(5830.0, (float) $response->json('account.shown'));
        $this->assertSame('matches', $this->days()[2]['state']);
    }

    // B8: a last check so old Needs you has stopped asking about it is no word either way any more — not a false "matches"
    public function test_a_check_older_than_the_gap_window_no_longer_matches(): void
    {
        Carbon::setTestNow('2026-12-22 10:00:00');
        $rainy = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS]);
        $this->typed($rainy, 10000, '2026-09-01 23:59:59');
        $this->typed($rainy, 10150, '2026-10-01 23:59:59');

        $this->show($rainy)->assertJsonPath('status.state', 'none');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function days(?Account $account = null): array
    {
        $account ??= $this->everyday;

        return app(Ledger::class)->gaps([$account], Carbon::parse('2026-11-01'))[$account->id];
    }

    private function show(Account $account)
    {
        return $this->actingAs(User::factory()->create())->getJson("/api/v1/accounts/{$account->id}")->assertOk();
    }

    private function spend(Account $account, float $amount, string $at): Transaction
    {
        return Transaction::factory()->create([
            'amount' => $amount,
            'brand_id' => $this->shop->id,
            'account_id' => $account->id,
            'direction' => Transaction::OUT,
            'created_at' => $at,
        ]);
    }

    private function income(Account $account, float $amount, string $at): Transaction
    {
        return Transaction::factory()->create([
            'amount' => $amount,
            'brand_id' => $this->salary->id,
            'account_id' => $account->id,
            'direction' => Transaction::IN,
            'created_at' => $at,
        ]);
    }

    // A check read from the SMS of $transaction: the balance right after it, as the bank shows it. THE PLACEMENT
    // RULE: a timed transaction's own moment; a midnight one (no real SMS here to time it by) falls to the end of
    // its day, after everything else that day.
    private function smsCheck(Transaction $transaction, float $balance): BalanceCheck
    {
        $createdAt = $transaction->created_at->format('Y-m-d H:i:s');
        $at = $transaction->created_at->format('H:i:s') === '00:00:00'
            ? $transaction->created_at->format('Y-m-d') . ' 23:59:59'
            : $createdAt;

        return BalanceCheck::create([
            'account_id' => $transaction->account_id,
            'at' => $at,
            'transaction_id' => $transaction->id,
            'balance' => $balance,
            'source' => BalanceCheck::SMS,
        ]);
    }

    private function typed(Account $account, float $balance, string $at): BalanceCheck
    {
        return BalanceCheck::create(['account_id' => $account->id, 'at' => $at, 'balance' => $balance, 'source' => BalanceCheck::TYPED]);
    }
}
