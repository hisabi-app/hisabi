<?php

namespace Tests\Feature\Api\V1\Metrics;

use App\Domains\Transaction\Models\Transaction;

class TotalExpensesMetricTest extends MetricsTestCase
{
    public function test_requires_authentication(): void
    {
        $response = $this->getJson('/api/v1/metrics/total-expenses');
        $response->assertUnauthorized();
    }

    public function test_returns_correct_value(): void
    {
        $this->actingAs($this->user);

        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 500]);
        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 300]);

        $response = $this->getJson('/api/v1/metrics/total-expenses?range=current-year');

        $response->assertOk();
        $this->assertEquals(800, $response->json('data.value'));
    }

    public function test_excludes_income(): void
    {
        $this->actingAs($this->user);

        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 500]);
        Transaction::factory()->create(['brand_id' => $this->incomeBrand->id, 'amount' => 5000]);

        $response = $this->getJson('/api/v1/metrics/total-expenses?range=current-year');

        $response->assertOk();
        $this->assertEquals(500, $response->json('data.value'));
    }

    public function test_range_ends_at_the_start_of_the_to_day(): void
    {
        $this->actingAs($this->user);

        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 100, 'created_at' => '2026-11-01 09:00:00']);
        // The older charts compare `to` as a bare date, so the `to` day after midnight isn't counted (unlike the Insights page)
        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 7, 'created_at' => '2026-11-30 12:00:00']);

        $response = $this->getJson('/api/v1/metrics/total-expenses?from=2026-11-01&to=2026-11-30');

        $response->assertOk();
        $this->assertEquals(100, $response->json('data.value'));
    }

    public function test_returns_zero_when_no_data(): void
    {
        $this->actingAs($this->user);

        $response = $this->getJson('/api/v1/metrics/total-expenses?range=current-year');

        $response->assertOk();
        $this->assertEquals(0, $response->json('data.value'));
    }
}
