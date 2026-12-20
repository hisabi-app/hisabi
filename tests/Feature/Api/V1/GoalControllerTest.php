<?php

namespace Tests\Feature\Api\V1;

use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Goal\Models\Goal;
use App\Domains\Home\Services\HomeService;
use App\Domains\Transaction\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A goal is a total to reach in some categories by a day. What they held before it started counts, and the
 * pace runs from that to the goal's amount on its last day.
 */
class GoalControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Category $savings;
    private Brand $savingsAccount;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-10 12:00:00');

        $this->user = User::factory()->create();
        $this->savings = Category::factory()->create(['name' => 'Savings', 'type' => Category::SAVINGS, 'color' => 'green', 'icon' => 'piggy-bank']);
        $this->savingsAccount = Brand::factory()->create(['name' => 'Savings Account', 'category_id' => $this->savings->id]);

        // 5,000 saved before the goal, then 2,000 in and 500 taken out after it started
        $this->transaction($this->savingsAccount, 5000, '2026-12-01 09:00:00');
        $this->transaction($this->savingsAccount, 2000, '2027-01-05 09:00:00');
        $this->transaction($this->savingsAccount, -500, '2027-01-08 09:00:00');

        // Money elsewhere doesn't count
        $salary = Category::factory()->create(['name' => 'Salary', 'type' => Category::INCOME]);
        $this->transaction(Brand::factory()->create(['category_id' => $salary->id]), 999, '2027-01-06 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_requires_authentication(): void
    {
        $this->getJson('/api/v1/goals')->assertStatus(401);
        $this->postJson('/api/v1/goals', [])->assertStatus(401);
    }

    public function test_a_goal_counts_what_its_categories_held_before_it_started(): void
    {
        $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings]);

        $goal = $this->actingAs($this->user)->getJson('/api/v1/goals')->assertOk()->json('data.0');

        $this->assertEquals(6500, $goal['progress']);
        $this->assertEquals(5000, $goal['start_balance']);
        $this->assertSame('green', $goal['color']);
        $this->assertSame([['id' => $this->savings->id, 'name' => 'Savings', 'type' => Category::SAVINGS, 'color' => 'green', 'icon' => 'piggy-bank']], $goal['categories']);
    }

    public function test_it_is_on_track_while_it_keeps_up_with_a_steady_pace(): void
    {
        $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings]);

        $goal = $this->actingAs($this->user)->getJson('/api/v1/goals')->json('data.0');

        // 90 days from 5,000 to 10,000; 9 have passed by the end of yesterday: 5,000 + 5,000 × 9 / 90
        $this->assertEquals(5500, $goal['expected']);
        $this->assertSame(Goal::ON_TRACK, $goal['status']);
        $this->assertEquals(0, $goal['behind_by']);
    }

    public function test_it_is_behind_once_it_falls_behind_the_pace(): void
    {
        $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings]);
        Carbon::setTestNow('2027-03-01 12:00:00');

        $goal = $this->actingAs($this->user)->getJson('/api/v1/goals')->json('data.0');

        // 59 of 90 days passed: 5,000 + 5,000 × 59 / 90 = 8,277.78, and 6,500 is saved
        $this->assertSame(Goal::BEHIND, $goal['status']);
        $this->assertEquals(1777.78, $goal['behind_by']);
    }

    public function test_a_little_behind_the_pace_is_still_on_track(): void
    {
        $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings]);
        // 14 days passed: 5,000 + 5,000 × 14 / 90 = 5,777.78, so 6,500 is ahead; take out 1,350 to be 627.78 behind
        Carbon::setTestNow('2027-01-15 12:00:00');
        $this->transaction($this->savingsAccount, -1350, '2027-01-14 09:00:00');

        $goal = $this->actingAs($this->user)->getJson('/api/v1/goals')->json('data.0');

        // 627.78 is more than 3% of the 5,000 the goal adds (150)
        $this->assertSame(Goal::BEHIND, $goal['status']);

        $this->transaction($this->savingsAccount, 500, '2027-01-14 10:00:00');
        $goal = $this->actingAs($this->user)->getJson('/api/v1/goals')->json('data.0');

        // 127.78 behind is within the 150
        $this->assertSame(Goal::ON_TRACK, $goal['status']);
        $this->assertEquals(0, $goal['behind_by']);
    }

    public function test_a_gap_that_rounds_to_zero_is_on_track_even_past_the_tolerance(): void
    {
        $category = Category::factory()->create(['type' => Category::SAVINGS]);
        $account = Brand::factory()->create(['category_id' => $category->id]);
        $this->transaction($account, 10000, '2026-12-31 09:00:00');
        $this->transaction($account, 4.6, '2027-01-01 09:00:00');
        $this->goal(10010, '2027-01-01', '2027-01-02', [$category]);
        Carbon::setTestNow('2027-01-02 12:00:00');

        $goal = $this->actingAs($this->user)->getJson('/api/v1/goals')->json('data.0');

        // Halfway: expected 10,000 + 10 × 1/2 = 10,005; 10,004.6 is held, 0.4 short — over the 0.3 tolerance
        // (3% of the 10 the goal adds), but rounds to no gap at all, like the amount shown on screen
        $this->assertEquals(10005, $goal['expected']);
        $this->assertSame(Goal::ON_TRACK, $goal['status']);
        $this->assertEquals(0, $goal['behind_by']);
    }

    public function test_it_is_on_track_on_its_first_day(): void
    {
        Carbon::setTestNow('2027-01-10 08:00:00');
        $this->goal(20000, '2027-01-10', '2027-06-30', [$this->savings]);

        $goal = $this->actingAs($this->user)->getJson('/api/v1/goals')->json('data.0');

        $this->assertEquals(6500, $goal['expected']);
        $this->assertSame(Goal::ON_TRACK, $goal['status']);
    }

    public function test_it_is_reached_once_the_categories_hold_its_amount(): void
    {
        $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings]);
        $this->transaction($this->savingsAccount, 3500, '2027-01-09 09:00:00');

        $this->assertSame(Goal::REACHED, $this->actingAs($this->user)->getJson('/api/v1/goals')->json('data.0.status'));
    }

    public function test_it_ends_short_once_its_last_day_has_passed(): void
    {
        $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings]);

        // Its last day counts in full
        Carbon::setTestNow('2027-03-31 23:00:00');
        $this->assertSame(Goal::BEHIND, $this->actingAs($this->user)->getJson('/api/v1/goals')->json('data.0.status'));

        Carbon::setTestNow('2027-04-01 00:30:00');
        $goal = $this->actingAs($this->user)->getJson('/api/v1/goals')->json('data.0');

        $this->assertSame(Goal::ENDED, $goal['status']);
        $this->assertEquals(3500, $goal['short_by']);
        $this->assertEquals(0, $goal['behind_by']);
    }

    public function test_a_goal_within_rounding_of_its_amount_is_reached_once_it_ends(): void
    {
        $this->goal(10000, '2027-01-01', '2027-01-31', [$this->savings]);
        // 6,500 already held, plus 3,499.75 more: 9,999.75, which rounds to 10,000 like the amounts on screen
        $this->transaction($this->savingsAccount, 3499.75, '2027-01-09 09:00:00');
        Carbon::setTestNow('2027-02-01 00:30:00');

        $this->assertSame(Goal::REACHED, $this->actingAs($this->user)->getJson('/api/v1/goals')->json('data.0.status'));
    }

    public function test_a_goal_can_count_any_category(): void
    {
        $carLoan = Category::factory()->create(['name' => 'Car loan', 'type' => Category::EXPENSES]);
        $bank = Brand::factory()->create(['category_id' => $carLoan->id]);
        $this->transaction($bank, 1000, '2026-11-15 09:00:00');
        $this->transaction($bank, 1500, '2027-01-02 09:00:00');
        $this->goal(20000, '2027-01-01', '2027-12-31', [$carLoan]);

        $goal = $this->actingAs($this->user)->getJson('/api/v1/goals')->json('data.0');

        $this->assertEquals(2500, $goal['progress']);
        $this->assertEquals(1000, $goal['start_balance']);
    }

    public function test_it_lists_goals_soonest_due_first(): void
    {
        $this->goal(10000, '2027-01-01', '2027-06-30', [$this->savings], 'Later');
        $this->goal(10000, '2027-01-01', '2027-02-28', [$this->savings], 'Sooner');

        $names = collect($this->actingAs($this->user)->getJson('/api/v1/goals')->json('data'))->pluck('name')->all();

        $this->assertSame(['Sooner', 'Later'], $names);
    }

    public function test_listing_goals_takes_the_same_queries_however_many_there_are(): void
    {
        $investing = Category::factory()->create(['type' => Category::INVESTMENT]);
        $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings]);
        $count = fn () => $this->queriesFor(fn () => $this->actingAs($this->user)->getJson('/api/v1/goals')->assertOk());
        $one = $count();

        foreach (range(1, 4) as $i) {
            $this->goal(10000 + $i, '2026-12-0' . $i, '2027-03-31', [$this->savings, $investing]);
        }

        $this->assertSame($one, $count());
    }

    public function test_it_creates_a_goal(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/v1/goals', [
            'name' => 'Rainy day',
            'amount' => 10000.5,
            'starts_on' => '2027-01-10',
            'due_on' => '2027-03-31',
            'category_ids' => [$this->savings->id],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('goal.name', 'Rainy day')
            ->assertJsonPath('goal.starts_on', '2027-01-10')
            ->assertJsonPath('goal.due_on', '2027-03-31')
            ->assertJsonPath('goal.status', Goal::ON_TRACK);
        $this->assertEquals(6500, $response->json('goal.progress'));
        $this->assertSame([$this->savings->id], Goal::sole()->categories->modelKeys());
    }

    public function test_it_refuses_a_goal_it_cant_count(): void
    {
        $valid = ['name' => 'Rainy day', 'amount' => 10000, 'starts_on' => '2027-01-10', 'due_on' => '2027-03-31', 'category_ids' => [$this->savings->id]];

        foreach ([
            'category_ids' => ['category_ids' => []],
            'due_on' => ['due_on' => '2027-01-09'],
            'amount' => ['amount' => 0],
            'name' => ['name' => ''],
            'starts_on' => ['starts_on' => '10/01/2027'],
        ] as $field => $change) {
            $this->actingAs($this->user)->postJson('/api/v1/goals', [...$valid, ...$change])->assertStatus(422)->assertJsonValidationErrors($field);
        }

        $this->actingAs($this->user)->postJson('/api/v1/goals', [...$valid, 'amount' => 10.1234])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->actingAs($this->user)->postJson('/api/v1/goals', [...$valid, 'category_ids' => [999]])->assertStatus(422)->assertJsonValidationErrors('category_ids.0');
        $this->assertSame(0, Goal::count());
    }

    public function test_it_updates_a_goal_and_keeps_the_day_it_started(): void
    {
        $goal = $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings]);
        $investing = Category::factory()->create(['type' => Category::INVESTMENT]);

        $this->actingAs($this->user)->putJson("/api/v1/goals/{$goal->id}", [
            'name' => 'House deposit',
            'amount' => 50000,
            'due_on' => '2027-12-31',
            'category_ids' => [$this->savings->id, $investing->id],
            'starts_on' => '2026-06-01',
        ])
            ->assertOk()
            ->assertJsonPath('goal.name', 'House deposit')
            ->assertJsonPath('goal.due_on', '2027-12-31')
            ->assertJsonPath('goal.starts_on', '2027-01-01');

        $this->assertEqualsCanonicalizing([$this->savings->id, $investing->id], $goal->fresh()->categories->modelKeys());
        $this->assertEquals(50000, $goal->fresh()->amount);
    }

    public function test_it_changes_only_what_it_is_given(): void
    {
        $goal = $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings], 'Rainy day');

        $this->actingAs($this->user)->putJson("/api/v1/goals/{$goal->id}", ['amount' => 12000])->assertOk();

        $goal->refresh();
        $this->assertSame('Rainy day', $goal->name);
        $this->assertSame('2027-03-31', $goal->due_on->toDateString());
        $this->assertSame([$this->savings->id], $goal->categories->modelKeys());
    }

    public function test_a_goal_cant_end_before_it_started(): void
    {
        $goal = $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings]);

        $this->actingAs($this->user)->putJson("/api/v1/goals/{$goal->id}", ['due_on' => '2026-12-31'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['due_on' => "The last day can't be before the goal started, on 1 Jan 2027."]);
    }

    public function test_it_deletes_a_goal_and_leaves_its_categories(): void
    {
        $goal = $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings]);

        $this->actingAs($this->user)->deleteJson("/api/v1/goals/{$goal->id}")
            ->assertOk()
            ->assertJsonPath('goal.id', $goal->id);

        $this->assertSame(0, Goal::count());
        $this->assertSame(0, DB::table('goal_category')->count());
        $this->assertTrue($this->savings->exists());
        $this->assertSame(4, Transaction::count());
        $this->actingAs($this->user)->deleteJson("/api/v1/goals/{$goal->id}")->assertNotFound();
    }

    public function test_its_detail_runs_the_total_day_by_day_and_lists_what_came_since_it_started(): void
    {
        $goal = $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings]);

        $detail = $this->actingAs($this->user)->getJson("/api/v1/goals/{$goal->id}/detail")->assertOk()->json('data');

        $this->assertSame('2027-01-01', $detail['running']['from']);
        // 1 to 10 January: 5,000 until the 2,000 on the 5th, then 500 out on the 8th
        $this->assertEquals([5000, 5000, 5000, 5000, 7000, 7000, 7000, 6500, 6500, 6500], $detail['running']['totals']);
        $this->assertEquals([-500, 2000], array_column($detail['transactions'], 'amount'));
        $this->assertEquals(6500, $detail['goal']['progress']);
    }

    public function test_its_detail_stops_at_its_last_day(): void
    {
        $goal = $this->goal(10000, '2027-01-01', '2027-01-06', [$this->savings]);

        $totals = $this->actingAs($this->user)->getJson("/api/v1/goals/{$goal->id}/detail")->json('data.running.totals');

        $this->assertCount(6, $totals);
    }

    public function test_it_says_what_categories_hold_now(): void
    {
        $this->actingAs($this->user)->getJson('/api/v1/goals/balance?' . http_build_query(['category_ids' => [$this->savings->id]]))
            ->assertOk()
            ->assertJsonPath('data.total', 6500);

        $this->actingAs($this->user)->getJson('/api/v1/goals/balance')->assertStatus(422);
    }

    public function test_deleting_a_category_takes_it_off_its_goals(): void
    {
        $investing = Category::factory()->create(['type' => Category::INVESTMENT]);
        $goal = $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings, $investing]);

        $this->actingAs($this->user)->deleteJson("/api/v1/categories/{$this->savings->id}")->assertOk();

        $this->assertSame([$investing->id], $goal->fresh()->categories->modelKeys());
        $this->assertEquals(0, $this->actingAs($this->user)->getJson('/api/v1/goals')->json('data.0.progress'));
    }

    public function test_the_budgets_page_shows_in_the_navigation_with_only_a_goal(): void
    {
        $this->assertFalse(app(HomeService::class)->getNavigation()['has_budgets']);

        $this->goal(10000, '2027-01-01', '2027-03-31', [$this->savings]);

        $this->assertTrue(app(HomeService::class)->getNavigation()['has_budgets']);
    }

    /**
     * @param array<int, Category> $categories
     */
    private function goal(float $amount, string $startsOn, string $dueOn, array $categories, string $name = 'Rainy day'): Goal
    {
        $goal = Goal::factory()->create(['name' => $name, 'amount' => $amount, 'starts_on' => $startsOn, 'due_on' => $dueOn]);
        $goal->categories()->attach(array_map(fn (Category $category) => $category->id, $categories));

        return $goal;
    }

    private function transaction(Brand $brand, float $amount, string $at): Transaction
    {
        return Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => $amount, 'created_at' => $at]);
    }

    private function queriesFor(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
