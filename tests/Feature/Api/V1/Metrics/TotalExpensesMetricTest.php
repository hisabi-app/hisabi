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

    public function test_the_to_day_counts_in_full(): void
    {
        $this->actingAs($this->user);

        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 100, 'created_at' => '2026-11-01 09:00:00']);
        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 7, 'created_at' => '2026-11-30 18:00:00']);
        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 50, 'created_at' => '2026-12-01 00:00:00']);

        $response = $this->getJson('/api/v1/metrics/total-expenses?from=2026-11-01&to=2026-11-30');

        $response->assertOk();
        $this->assertEquals(107, $response->json('data.value'));
    }

    public function test_previous_is_the_same_number_of_whole_days_before(): void
    {
        $this->actingAs($this->user);

        // 1–30 Nov is compared with 2–31 Oct, the 31st counted in full
        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 20, 'created_at' => '2026-10-01 12:00:00']);
        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 30, 'created_at' => '2026-10-02 00:00:00']);
        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 4, 'created_at' => '2026-10-31 21:00:00']);

        $response = $this->getJson('/api/v1/metrics/total-expenses?from=2026-11-01&to=2026-11-30');

        $response->assertOk();
        $this->assertEquals(34, $response->json('data.previous'));
    }

    public function test_returns_zero_when_no_data(): void
    {
        $this->actingAs($this->user);

        $response = $this->getJson('/api/v1/metrics/total-expenses?range=current-year');

        $response->assertOk();
        $this->assertEquals(0, $response->json('data.value'));
    }
}
