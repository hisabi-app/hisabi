<?php

namespace Tests\Feature\Api\V1;

use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /api/v1/glasses and its widget, with made-up brands, budgets and amounts.
 */
class GlassesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-13 18:00:00');
        config(['hisabi.currency' => 'AED']);
        $this->user = User::factory()->create();
        $this->token = $this->user->createToken('glasses', ['glasses:read'])->plainTextToken;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_requires_a_token(): void
    {
        $this->getJson('/api/v1/glasses')->assertStatus(401);
        $this->getJson('/api/v1/glasses/widget')->assertStatus(401);
    }

    public function test_a_session_is_not_enough(): void
    {
        // Sanctum is for device tokens only (sanctum.guard is empty)
        $this->actingAs($this->user)->getJson('/api/v1/glasses')->assertStatus(401);
    }

    public function test_it_refuses_tokens_not_made_for_the_glasses(): void
    {
        $syncToken = $this->user->createToken('mac', ['sms:sync'])->plainTextToken;
        // Like the ones the removed /api/login made: every ability, never expiring
        $unscopedToken = $this->user->createToken('legacy')->plainTextToken;

        foreach ([$syncToken, $unscopedToken] as $token) {
            $this->withToken($token)->getJson('/api/v1/glasses')->assertStatus(403);
            $this->getJson('/api/v1/glasses/widget?token=' . urlencode($token))->assertStatus(403);
        }
    }

    public function test_a_glasses_token_cannot_sync_sms(): void
    {
        $this->withToken($this->token)
            ->postJson('/api/v1/sms/sync', ['messages' => [[
                'guid' => 'guid-1',
                'sender' => 'ExampleBank',
                'received_at' => '2026-11-13T13:30:00+04:00',
                'text' => 'some message',
            ]]])
            ->assertStatus(403);
    }

    public function test_it_returns_the_kiosk_summary(): void
    {
        $brand = Brand::factory()->create(['category_id' => Category::factory()->create()->id]);
        Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 150, 'created_at' => '2026-11-02 09:00:00']);
        Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 230, 'created_at' => '2026-10-05 09:00:00']);

        $this->withToken($this->token)
            ->getJson('/api/v1/glasses')
            ->assertOk()
            ->assertJsonPath('data.spent', 150)
            ->assertJsonPath('data.spent_last_month_to_date', 230)
            ->assertJsonStructure(['data' => ['budgets', 'categories', 'latest', 'last_month_daily']]);
    }

    public function test_only_the_widget_takes_its_token_from_the_query(): void
    {
        $this->getJson('/api/v1/glasses?token=' . urlencode($this->token))->assertStatus(401);
        $this->getJson('/api/v1/glasses/widget?token=' . urlencode($this->token))->assertOk();
    }

    public function test_the_widget_shows_the_month_and_the_budgets_that_need_attention_first(): void
    {
        $dining = Category::factory()->create(['name' => 'Dining']);
        $groceries = Category::factory()->create(['name' => 'Groceries']);
        $transport = Category::factory()->create(['name' => 'Transport']);
        $bakery = Brand::factory()->create(['name' => 'Corner Bakery', 'category_id' => $dining->id]);
        $market = Brand::factory()->create(['name' => 'Green Market', 'category_id' => $groceries->id]);
        $taxi = Brand::factory()->create(['name' => 'City Taxi', 'category_id' => $transport->id]);

        // Created in another order than they should show
        $this->budget('Transport', 1000, $transport);
        $this->budget('Fun', 500, Category::factory()->create());
        $this->budget('Groceries', 1000, $groceries);
        $this->budget('Dining', 100, $dining);
        $this->budget('Emergency fund', 5000, $groceries, saving: true);

        Transaction::factory()->create(['brand_id' => $market->id, 'amount' => 1000, 'created_at' => '2026-10-10 09:00:00']);
        Transaction::factory()->create(['brand_id' => $market->id, 'amount' => 600, 'created_at' => '2026-11-03 09:00:00']);
        Transaction::factory()->create(['brand_id' => $taxi->id, 'amount' => 100, 'created_at' => '2026-11-04 09:00:00']);
        Transaction::factory()->create(['brand_id' => $bakery->id, 'amount' => 72.65, 'created_at' => '2026-11-05 09:00:00']);
        Transaction::factory()->create(['brand_id' => $bakery->id, 'amount' => 47.35, 'created_at' => '2026-11-13 00:00:00']);

        $this->getJson('/api/v1/glasses/widget?token=' . urlencode($this->token))
            ->assertOk()
            ->assertExactJson([
                'spent' => 'AED 820 spent',
                'pace' => 'AED 180 less than this time last month',
                // Over, then ahead of the month's pace, then the fullest; a saving budget isn't one of them
                'budgetNames' => "Dining\nGroceries\nTransport",
                'budgetStatus' => "AED 20 over\nAED 400 left\nAED 900 left",
                'latest' => 'Latest: Corner Bakery · AED 47.35 · Today',
            ]);
    }

    public function test_the_widget_before_anything_is_spent(): void
    {
        $this->getJson('/api/v1/glasses/widget?token=' . urlencode($this->token))
            ->assertOk()
            ->assertExactJson([
                'spent' => 'AED 0 spent',
                // Nothing to compare with (0 vs 0), same as the kiosk showing no comparison
                'pace' => '',
                'budgetNames' => 'No budgets yet',
                'budgetStatus' => '',
                'latest' => '',
            ]);
    }

    public function test_the_widget_pace_with_nothing_last_month_to_compare(): void
    {
        $category = Category::factory()->create();
        $brand = Brand::factory()->create(['category_id' => $category->id]);
        Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 300, 'created_at' => '2026-11-10 09:00:00']);

        // Spending this month but none in October: nothing to compare with, so no pace line (not "more than last month")
        $this->getJson('/api/v1/glasses/widget?token=' . urlencode($this->token))
            ->assertOk()
            ->assertJsonPath('pace', '');
    }

    public function test_the_widget_budget_names_with_only_a_saving_budget(): void
    {
        $category = Category::factory()->create();
        $this->budget('Emergency fund', 5000, $category, saving: true);

        // A saving budget isn't listed here (the kiosk draws it as a ring instead), but it isn't "no budgets" either
        $this->getJson('/api/v1/glasses/widget?token=' . urlencode($this->token))
            ->assertOk()
            ->assertJsonPath('budgetNames', '');
    }

    private function budget(string $name, float $amount, Category $category, bool $saving = false): void
    {
        $budget = Budget::factory()->create([
            'name' => $name,
            'amount' => $amount,
            'start_at' => '2026-01-01',
            'reoccurrence' => Budget::MONTHLY,
            'saving' => $saving,
        ]);
        $budget->categories()->attach($category->id);
    }
}
