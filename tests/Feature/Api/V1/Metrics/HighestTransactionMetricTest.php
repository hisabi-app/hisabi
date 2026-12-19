<?php

namespace Tests\Feature\Api\V1\Metrics;

use App\Domains\Metrics\Metrics\HighestTransactionMetric;
use App\Domains\Transaction\Models\Transaction;

class HighestTransactionMetricTest extends MetricsTestCase
{
    public function test_requires_authentication(): void
    {
        $response = $this->getJson('/api/v1/metrics/highest-transaction');
        $response->assertUnauthorized();
    }

    public function test_returns_highest_transaction_by_category(): void
    {
        $this->actingAs($this->user);

        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 100]);
        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 500]);
        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 300]);

        $response = $this->getJson('/api/v1/metrics/highest-transaction?range=current-year');

        $response->assertOk();
        $data = $response->json('data');
        $this->assertIsArray($data);
        $foodCategory = collect($data)->firstWhere('label', 'Food');
        $this->assertEquals(500, $foodCategory['value']);
    }

    public function test_groups_by_category(): void
    {
        $this->actingAs($this->user);

        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 500]);
        Transaction::factory()->create(['brand_id' => $this->incomeBrand->id, 'amount' => 5000]);

        $response = $this->getJson('/api/v1/metrics/highest-transaction?range=current-year');

        $response->assertOk();
        $data = $response->json('data');
        $this->assertCount(2, $data);
    }

    public function test_values_are_numbers(): void
    {
        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 100]);
        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 500]);

        // Never the string MySQL returns for an aggregate over a decimal column
        $this->assertIsFloat(collect((new HighestTransactionMetric())->calculate())->firstWhere('label', 'Food')['value']);
    }

    public function test_returns_empty_array_when_no_data(): void
    {
        $this->actingAs($this->user);

        $response = $this->getJson('/api/v1/metrics/highest-transaction?range=current-year');

        $response->assertOk();
        $this->assertIsArray($response->json('data'));
        $this->assertEmpty($response->json('data'));
    }
}
