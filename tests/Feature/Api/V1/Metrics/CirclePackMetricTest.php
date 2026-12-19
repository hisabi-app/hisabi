<?php

namespace Tests\Feature\Api\V1\Metrics;

use App\Domains\Category\Models\Category;
use App\Domains\Brand\Models\Brand;
use App\Domains\Transaction\Models\Transaction;

class CirclePackMetricTest extends MetricsTestCase
{
    public function test_requires_authentication(): void
    {
        $response = $this->getJson('/api/v1/metrics/circle-pack');
        $response->assertUnauthorized();
    }

    public function test_returns_hierarchical_data(): void
    {
        $this->actingAs($this->user);

        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 300]);
        Transaction::factory()->create(['brand_id' => $this->incomeBrand->id, 'amount' => 5000]);

        $response = $this->getJson('/api/v1/metrics/circle-pack?range=current-year');

        $response->assertOk();
        $data = $response->json('data');
        $this->assertIsArray($data);
        $this->assertArrayHasKey('children', $data);
    }

    public function test_groups_by_category_and_brand(): void
    {
        $this->actingAs($this->user);

        $groceryBrand = Brand::factory()->create(['category_id' => $this->expensesCategory->id, 'name' => 'Grocery Store']);

        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 300]);
        Transaction::factory()->create(['brand_id' => $groceryBrand->id, 'amount' => 500]);

        $response = $this->getJson('/api/v1/metrics/circle-pack?range=current-year');

        $response->assertOk();
        $data = $response->json('data');
        $this->assertArrayHasKey('children', $data);
    }

    public function test_sums_each_brand_under_its_type_and_category(): void
    {
        $this->actingAs($this->user);

        $grocery = Brand::factory()->create(['category_id' => $this->expensesCategory->id, 'name' => 'Grocery Store']);
        $uncategorized = Brand::factory()->create(['category_id' => null, 'name' => 'Somewhere New']);

        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 300]);
        Transaction::factory()->create(['brand_id' => $this->expensesBrand->id, 'amount' => 25.5]);
        Transaction::factory()->create(['brand_id' => $grocery->id, 'amount' => 500]);
        Transaction::factory()->create(['brand_id' => $this->incomeBrand->id, 'amount' => 5000]);
        // A brand without a category has nowhere to sit
        Transaction::factory()->create(['brand_id' => $uncategorized->id, 'amount' => 70]);

        $data = $this->getJson('/api/v1/metrics/circle-pack')->assertOk()->json('data');

        $byType = collect($data['children'])->keyBy('label');
        $this->assertEqualsCanonicalizing([Category::EXPENSES, Category::INCOME], $byType->keys()->all());

        $food = collect($byType[Category::EXPENSES]['children'])->firstWhere('label', 'Food');
        $this->assertEqualsCanonicalizing(
            [['label' => 'Restaurant', 'value' => 325.5], ['label' => 'Grocery Store', 'value' => 500]],
            collect($food['children'])->map(fn ($brand) => ['label' => $brand['label'], 'value' => $brand['value']])->all()
        );

        $salary = collect($byType[Category::INCOME]['children'])->firstWhere('label', 'Salary');
        $this->assertEquals([['label' => 'Company A', 'value' => 5000]], collect($salary['children'])->map(fn ($brand) => ['label' => $brand['label'], 'value' => $brand['value']])->all());
    }

    public function test_returns_empty_children_when_no_data(): void
    {
        $this->actingAs($this->user);

        $response = $this->getJson('/api/v1/metrics/circle-pack?range=current-year');

        $response->assertOk();
        $data = $response->json('data');
        $this->assertIsArray($data);
        $this->assertArrayHasKey('children', $data);
        $this->assertEmpty($data['children']);
    }
}
