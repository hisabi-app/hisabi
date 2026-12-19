<?php

namespace Tests\Feature\Api\V1;

use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Deleting a brand or a category never deletes what's under it, and a transaction left
 * without a brand keeps the shape every screen (and yesterday's kiosk JS) reads.
 */
class TransactionsWithoutBrandTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        Carbon::setTestNow('2026-11-13 18:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_deleting_a_brand_keeps_its_transactions(): void
    {
        $brand = Brand::factory()->create(['category_id' => Category::factory()->create()->id]);
        $transaction = Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 25]);

        $this->actingAs($this->user)
            ->deleteJson("/api/v1/brands/{$brand->id}")
            ->assertOk()
            ->assertJsonPath('brand.id', $brand->id);

        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'brand_id' => null, 'amount' => 25]);
    }

    public function test_deleting_a_category_keeps_its_brands_and_transactions(): void
    {
        $category = Category::factory()->create();
        $brand = Brand::factory()->create(['category_id' => $category->id]);
        $transaction = Transaction::factory()->create(['brand_id' => $brand->id]);

        $this->actingAs($this->user)
            ->deleteJson("/api/v1/categories/{$category->id}")
            ->assertOk()
            ->assertJsonPath('category.id', $category->id);

        $this->assertDatabaseHas('brands', ['id' => $brand->id, 'category_id' => null]);
        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'brand_id' => $brand->id]);
    }

    public function test_the_kiosk_still_sends_a_brand_with_a_name(): void
    {
        $brand = Brand::factory()->create(['name' => 'Sample Bakery', 'category_id' => Category::factory()->create()->id]);
        Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 18, 'created_at' => '2026-11-13 10:00:00']);
        $this->actingAs($this->user)->deleteJson("/api/v1/brands/{$brand->id}")->assertOk();

        // The tablet's JS reads latest.brand.name and latest.brand.category
        $this->actingAs($this->user)
            ->getJson('/api/v1/kiosk')
            ->assertOk()
            ->assertJsonPath('data.latest.brand', ['id' => null, 'name' => 'No brand', 'category' => null])
            ->assertJsonPath('data.latest.amount', 18)
            ->assertJsonPath('data.spent', 0);
    }

    public function test_home_lists_it_in_recent_and_counts_it_in_needs_you(): void
    {
        Transaction::factory()->count(2)->create(['brand_id' => null, 'created_at' => '2026-11-12 10:00:00']);

        $this->actingAs($this->user)
            ->getJson('/api/v1/home')
            ->assertOk()
            ->assertJsonPath('data.needs_you.no_brand', 2)
            ->assertJsonPath('data.recent.0.brand.name', 'No brand')
            ->assertJsonPath('data.recent.0.brand.id', null);
    }

    public function test_needs_you_has_nothing_when_every_transaction_has_a_brand(): void
    {
        Transaction::factory()->create(['brand_id' => Brand::factory()->create()->id]);

        $this->actingAs($this->user)
            ->getJson('/api/v1/home')
            ->assertOk()
            ->assertJsonPath('data.needs_you.no_brand', 0);
    }

    public function test_the_transactions_list_can_show_only_those_without_a_brand(): void
    {
        $brand = Brand::factory()->create(['name' => 'Sample Florist']);
        Transaction::factory()->create(['brand_id' => $brand->id]);
        $orphan = Transaction::factory()->create(['brand_id' => null]);

        $this->actingAs($this->user)
            ->getJson('/api/v1/transactions?filter[brand_id]=none')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $orphan->id)
            ->assertJsonPath('data.0.brand.name', 'No brand');

        $this->actingAs($this->user)
            ->getJson("/api/v1/transactions?filter[brand_id]={$brand->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.brand.name', 'Sample Florist');
    }

    public function test_picking_a_brand_gives_it_one_again(): void
    {
        $brand = Brand::factory()->create();
        $orphan = Transaction::factory()->create(['brand_id' => null, 'amount' => 40, 'created_at' => '2026-11-10']);

        $this->actingAs($this->user)
            ->putJson("/api/v1/transactions/{$orphan->id}", [
                'amount' => 40,
                'brand_id' => $brand->id,
                'created_at' => '2026-11-10',
            ])
            ->assertOk();

        $this->assertSame($brand->id, $orphan->fresh()->brand_id);
    }

    public function test_categories_say_how_many_brands_they_have(): void
    {
        $category = Category::factory()->create();
        Brand::factory()->count(3)->create(['category_id' => $category->id]);

        $this->actingAs($this->user)
            ->getJson('/api/v1/categories/all')
            ->assertOk()
            ->assertJsonPath('data.0.brandsCount', 3);
    }
}
