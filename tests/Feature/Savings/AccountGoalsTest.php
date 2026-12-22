<?php

namespace Tests\Feature\Savings;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Category\Models\Category;
use App\Domains\Goal\Models\Goal;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Services\TransferService;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A goal can track accounts instead of categories: its progress is what they hold now in the main currency (a debt
 * counts as its negative), paced from what they held at the end of its first day. Invented accounts and amounts.
 */
class AccountGoalsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Account $everyday;
    private Account $rainy;
    private Account $carLoan;
    private Account $fund;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-10 12:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->user = User::factory()->create();
        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT, 'currency' => 'AED']);
        $this->rainy = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS, 'currency' => 'AED']);
        $this->carLoan = Account::factory()->create(['name' => 'Car loan', 'kind' => Account::LOAN, 'currency' => 'AED']);
        $this->fund = Account::factory()->create(['name' => 'Index fund', 'kind' => Account::INVESTMENT, 'currency' => 'USD']);

        // 5,000 in Rainy day and 20,000 owed on the car at the end of the year, 1,000 USD in the fund
        $this->check($this->rainy, 5000, '2026-12-31 23:59:59');
        $this->check($this->carLoan, 20000, '2026-12-31 23:59:59');
        $this->check($this->fund, 1000, '2026-12-31 23:59:59');
        $this->check($this->everyday, 30000, '2026-12-31 23:59:59');

        // Then 2,000 put aside and 500 taken back, and 1,000 paid toward the car, all from Everyday
        $transfers = app(TransferService::class);
        $transfers->create($this->everyday->id, $this->rainy->id, 2000, null, '2027-01-05 09:00:00');
        $transfers->create($this->rainy->id, $this->everyday->id, 500, null, '2027-01-08 09:00:00');
        $transfers->create($this->everyday->id, $this->carLoan->id, 1000, null, '2027-01-06 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_goal_over_an_account_counts_its_balance_paced_from_the_end_of_its_first_day(): void
    {
        $goal = $this->goal(10000, '2027-01-01', '2027-03-31', [$this->rainy]);

        $data = $this->actingAs($this->user)->getJson('/api/v1/goals')->assertOk()->json('data.0');

        $this->assertSame($goal->id, $data['id']);
        $this->assertEquals(6500, $data['progress']);
        $this->assertEquals(5000, $data['start_balance']);
        // 90 days from 5,000 to 10,000; 9 have passed by the end of yesterday
        $this->assertEquals(5500, $data['expected']);
        $this->assertSame(Goal::ON_TRACK, $data['status']);
        $this->assertSame([['id' => $this->rainy->id, 'name' => 'Rainy day', 'kind' => Account::SAVINGS]], $data['accounts']);
        $this->assertSame([], $data['categories']);
        $this->assertNull($data['color']);
    }

    public function test_a_debt_counts_as_its_negative_and_another_currency_at_its_rate(): void
    {
        $this->goal(10000, '2027-01-01', '2027-12-31', [$this->rainy, $this->carLoan], 'Net of the car');
        $this->goal(10000, '2027-01-01', '2027-12-31', [$this->fund], 'Fund');

        $goals = collect($this->actingAs($this->user)->getJson('/api/v1/goals')->assertOk()->json('data'))->keyBy('name');

        // 6,500 held less 19,000 owed now; 5,000 less 20,000 at the start: paying the car down is progress
        $this->assertEquals(-12500, $goals['Net of the car']['progress']);
        $this->assertEquals(-15000, $goals['Net of the car']['start_balance']);
        // 1,000 USD at the dollar's peg
        $this->assertEquals(3672.5, $goals['Fund']['progress']);
    }

    public function test_it_is_created_and_changed_with_accounts_or_categories_never_both(): void
    {
        $savings = Category::factory()->create(['name' => 'Saving', 'type' => Category::SAVINGS]);
        $fields = ['name' => 'Rainy day', 'amount' => 10000, 'starts_on' => '2027-01-10', 'due_on' => '2027-06-30'];

        $created = $this->actingAs($this->user)->postJson('/api/v1/goals', [...$fields, 'account_ids' => [$this->rainy->id]])
            ->assertCreated()
            ->assertJsonPath('goal.accounts.0.name', 'Rainy day')
            ->assertJsonPath('goal.categories', [])
            ->json('goal');

        // Started today: it starts from what Rainy day holds now
        $this->assertEquals(6500, $created['progress']);
        $this->assertEquals(6500, $created['start_balance']);
        $this->assertSame(Goal::ON_TRACK, $created['status']);

        $this->postJson('/api/v1/goals', [...$fields, 'account_ids' => [$this->rainy->id], 'category_ids' => [$savings->id]])
            ->assertStatus(422)->assertJsonValidationErrors('category_ids');
        $this->postJson('/api/v1/goals', $fields)->assertStatus(422)->assertJsonValidationErrors(['category_ids', 'account_ids']);
        $this->postJson('/api/v1/goals', [...$fields, 'account_ids' => [999]])->assertStatus(422)->assertJsonValidationErrors('account_ids.0');

        // Tracking categories instead takes it off its accounts, and back
        $this->putJson("/api/v1/goals/{$created['id']}", ['category_ids' => [$savings->id]])
            ->assertOk()->assertJsonPath('goal.accounts', [])->assertJsonPath('goal.categories.0.id', $savings->id);
        $this->putJson("/api/v1/goals/{$created['id']}", ['account_ids' => [$this->rainy->id, $this->fund->id]])
            ->assertOk()->assertJsonPath('goal.categories', [])->assertJsonCount(2, 'goal.accounts');
        $this->putJson("/api/v1/goals/{$created['id']}", ['account_ids' => [$this->rainy->id], 'category_ids' => [$savings->id]])
            ->assertStatus(422)->assertJsonValidationErrors('category_ids');

        $this->assertSame(0, DB::table('goal_category')->count());
        $this->assertSame(2, DB::table('goal_account')->count());
    }

    public function test_the_balance_a_new_goal_starts_from_reads_accounts_too(): void
    {
        $this->actingAs($this->user)
            ->getJson('/api/v1/goals/balance?' . http_build_query(['account_ids' => [$this->rainy->id, $this->carLoan->id]]))
            ->assertOk()
            ->assertExactJson(['data' => ['total' => -12500]]);
    }

    public function test_the_detail_runs_the_accounts_balance_day_by_day_with_their_transfers(): void
    {
        $goal = $this->goal(10000, '2027-01-04', '2027-03-31', [$this->rainy]);

        $detail = $this->actingAs($this->user)->getJson("/api/v1/goals/{$goal->id}/detail")->assertOk()->json('data');

        $this->assertSame('2027-01-04', $detail['running']['from']);
        // 4 to 10 Jan: 2,000 in on the 5th, 500 out on the 8th
        $this->assertEquals([5000, 7000, 7000, 7000, 6500, 6500, 6500], $detail['running']['totals']);
        $this->assertEquals([500, 2000], array_column($detail['transactions'], 'amount'));
        $this->assertSame(['Everyday', 'Rainy day'], [$detail['transactions'][0]['transfer']['to']['name'], $detail['transactions'][1]['transfer']['to']['name']]);
    }

    public function test_every_goal_over_accounts_takes_a_fixed_number_of_queries(): void
    {
        $this->goal(10000, '2027-01-01', '2027-03-31', [$this->rainy]);
        $this->goal(10000, '2027-01-02', '2027-03-31', [$this->fund]);
        $few = $this->queries(fn () => $this->actingAs($this->user)->getJson('/api/v1/goals')->assertOk());

        $this->goal(10000, '2027-01-03', '2027-03-31', [$this->carLoan, $this->rainy]);
        $this->goal(10000, '2027-01-05', '2027-03-31', [$this->everyday]);
        $this->goal(10000, '2027-01-06', '2027-03-31', [$this->fund, $this->everyday]);

        $this->assertSame($few, $this->queries(fn () => $this->actingAs($this->user)->getJson('/api/v1/goals')->assertOk()));
    }

    public function test_deleting_an_account_takes_it_off_its_goals(): void
    {
        $goal = $this->goal(10000, '2027-01-01', '2027-03-31', [$this->rainy, $this->fund]);

        $this->actingAs($this->user)->deleteJson("/api/v1/accounts/{$this->fund->id}")->assertOk();

        $this->assertSame([$this->rainy->id], $goal->accounts()->pluck('accounts.id')->all());
        $this->assertSame(0, DB::table('goal_account')->where('account_id', $this->fund->id)->count());
    }

    /**
     * @param  array<int, Account>  $accounts
     */
    private function goal(float $amount, string $startsOn, string $dueOn, array $accounts, string $name = 'Rainy day'): Goal
    {
        $goal = Goal::factory()->create(['name' => $name, 'amount' => $amount, 'starts_on' => $startsOn, 'due_on' => $dueOn]);
        $goal->accounts()->attach(array_map(fn (Account $account) => $account->id, $accounts));

        return $goal;
    }

    private function check(Account $account, float $balance, string $at): void
    {
        BalanceCheck::query()->create(['account_id' => $account->id, 'at' => $at, 'balance' => $balance, 'source' => BalanceCheck::TYPED]);
    }

    private function queries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
