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
 * A budget period runs from its start up to, not including, the moment the next one starts, on every screen.
 * An SMS without a time is stored at 00:00, so one on the 1st must count in the new month only.
 */
class BudgetPeriodBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Budget $budget;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 12:00:00');

        $this->user = User::factory()->create();
        $dining = Category::factory()->create(['name' => 'Dining', 'type' => Category::EXPENSES]);
        $cafe = Brand::factory()->create(['name' => 'Corner Cafe', 'category_id' => $dining->id]);

        $this->budget = Budget::factory()->create(['name' => 'Dining out', 'amount' => 1000, 'start_at' => '2026-01-01', 'reoccurrence' => Budget::MONTHLY]);
        $this->budget->categories()->attach($dining->id);

        Transaction::factory()->create(['brand_id' => $cafe->id, 'amount' => 5, 'created_at' => '2026-11-30 22:00:00']);
        // A timeless SMS on the 1st: December's, not November's
        Transaction::factory()->create(['brand_id' => $cafe->id, 'amount' => 30, 'created_at' => '2026-12-01 00:00:00']);
        Transaction::factory()->create(['brand_id' => $cafe->id, 'amount' => 10, 'created_at' => '2026-12-05 09:00:00']);
        // The first moment of January's period stays out of December's
        Transaction::factory()->create(['brand_id' => $cafe->id, 'amount' => 700, 'created_at' => '2027-01-01 00:00:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_budgets_list_counts_the_boundary_in_the_new_period_only(): void
    {
        $this->actingAs($this->user)
            ->getJson('/api/v1/budgets')
            ->assertOk()
            ->assertJsonPath('data.0.total_transactions_amount', 40);
    }

    public function test_the_budget_detail_counts_the_boundary_in_the_new_period_only(): void
    {
        $this->actingAs($this->user)
            ->getJson("/api/v1/budgets/{$this->budget->id}/detail")
            ->assertOk()
            ->assertJsonPath('data.budget.total_transactions_amount', 40)
            ->assertJsonPath('data.brands.0.total', 40)
            ->assertJsonPath('data.brands.0.count', 2)
            ->assertJsonCount(2, 'data.transactions');
    }

    public function test_home_and_the_kiosk_count_the_boundary_in_the_new_period_only(): void
    {
        $this->actingAs($this->user)
            ->getJson('/api/v1/home')
            ->assertOk()
            ->assertJsonPath('data.budgets.0.total_transactions_amount', 40);

        $this->actingAs($this->user)
            ->getJson('/api/v1/kiosk')
            ->assertOk()
            ->assertJsonPath('data.budgets.0.total_transactions_amount', 40);
    }

    public function test_the_history_counts_the_boundary_in_the_new_period_only(): void
    {
        $this->actingAs($this->user)
            ->getJson('/api/v1/budgets/history?from=2026-11-01&to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.0.periods.0.start_date', '2026-11-01')
            ->assertJsonPath('data.0.periods.0.spent', 5)
            ->assertJsonPath('data.0.periods.1.start_date', '2026-12-01')
            ->assertJsonPath('data.0.periods.1.spent', 40);
    }
}
