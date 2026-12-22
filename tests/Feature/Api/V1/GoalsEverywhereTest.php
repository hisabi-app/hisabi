<?php

namespace Tests\Feature\Api\V1;

use App\Domains\AI\Agents\FinanceAssistant;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Goal\Models\Goal;
use App\Domains\Transaction\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Prompts\AgentPrompt;
use Tests\TestCase;

/**
 * Goals beyond the Budgets page: rings on the home and the kiosk, and Ask Claude knowing where they stand.
 * A goal that's behind stays out of Needs you.
 */
class GoalsEverywhereTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Goal $goal;
    private Goal $pastGoal;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-01 18:00:00');

        $this->user = User::factory()->create();
        $savings = Category::factory()->create(['name' => 'Savings', 'type' => Category::SAVINGS, 'color' => 'green']);
        $account = Brand::factory()->create(['name' => 'Savings Account', 'category_id' => $savings->id]);
        Transaction::factory()->create(['brand_id' => $account->id, 'amount' => 5000, 'created_at' => '2026-12-01 09:00:00']);
        Transaction::factory()->create(['brand_id' => $account->id, 'amount' => 1500, 'created_at' => '2027-01-05 09:00:00']);

        // 59 of 90 days passed: 5,000 + 5,000 × 59 / 90 = 8,277.78 expected, 6,500 there: behind by 1,777.78
        $this->goal = Goal::factory()->create(['name' => 'Rainy day', 'amount' => 10000, 'starts_on' => '2027-01-01', 'due_on' => '2027-03-31']);
        $this->goal->categories()->attach($savings->id);

        // Due before test-now, short of its amount: an ended goal, which must stay off the home and the
        // kiosk's few rings (it still counts for Ask Claude, which can answer about past goals too)
        $this->pastGoal = Goal::factory()->create(['name' => 'Spring trip', 'amount' => 10000, 'starts_on' => '2027-01-01', 'due_on' => '2027-02-15']);
        $this->pastGoal->categories()->attach($savings->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_home_has_the_goals_and_a_behind_goal_stays_out_of_needs_you(): void
    {
        $home = $this->actingAs($this->user)->getJson('/api/v1/home')->assertOk()->json('data');

        $this->assertSame('Rainy day', $home['goals'][0]['name']);
        $this->assertSame(Goal::BEHIND, $home['goals'][0]['status']);
        $this->assertEquals(6500, $home['goals'][0]['progress']);
        $this->assertSame([], $home['needs_you']['budgets']);
        // The ended goal (due before test-now) stays off the home entirely
        $this->assertSame(['Rainy day'], collect($home['goals'])->pluck('name')->all());
    }

    public function test_the_kiosk_has_the_goals(): void
    {
        $data = $this->actingAs($this->user)->getJson('/api/v1/kiosk')->assertOk()->json('data');

        $this->assertSame('Rainy day', $data['goals'][0]['name']);
        $this->assertSame(Goal::BEHIND, $data['goals'][0]['status']);
        // The ended goal doesn't take one of the kiosk's few goal rings
        $this->assertSame(['Rainy day'], collect($data['goals'])->pluck('name')->all());
    }

    public function test_the_kiosk_offers_to_ask_about_the_goals(): void
    {
        config(['ai.providers.anthropic.key' => 'test', 'ai.providers.openai.key' => null]);

        $this->assertContains('How are my goals?', $this->actingAs($this->user)->getJson('/api/v1/kiosk')->json('data.assistant.suggestions'));
    }

    public function test_the_kiosk_does_not_offer_to_ask_about_goals_once_they_have_all_ended(): void
    {
        config(['ai.providers.anthropic.key' => 'test', 'ai.providers.openai.key' => null]);
        // Only the ended goal is left
        $this->goal->categories()->detach();
        $this->goal->delete();

        $this->assertNotContains('How are my goals?', $this->actingAs($this->user)->getJson('/api/v1/kiosk')->json('data.assistant.suggestions'));
    }

    public function test_ask_claude_has_the_goals_ready_and_can_show_them(): void
    {
        config(['ai.providers.anthropic.key' => 'test', 'ai.providers.openai.key' => 'test']);
        // The savings balance (c1) is prepared ahead (nothing was spent this month), then the goals (c2)
        FinanceAssistant::fake([
            ['title' => 'Your goals', 'say' => 'Rainy day is 1,778 behind.', 'cards' => ['c2']],
        ])->preventStrayPrompts();

        $this->actingAs($this->user)
            ->postJson('/api/v1/kiosk/ask', ['question' => 'How are my goals?'])
            ->assertOk()
            ->assertJsonPath('data.cards.0.type', 'goals')
            ->assertJsonPath('data.cards.0.goals.0.name', 'Rainy day')
            // The running goal comes before the ended one, even though Claude can still be asked about both
            ->assertJsonPath('data.cards.0.goals.1.name', 'Spring trip');

        FinanceAssistant::assertPrompted(fn (AgentPrompt $prompt) => str_contains(
            $prompt->agent->instructions(),
            'c2: goals (what their categories hold now, all time, or their accounts now, against the amount to reach by the day): Rainy day 6,500 of 10,000 by 31 Mar 2027, behind by 1,778'
        ));
    }
}
