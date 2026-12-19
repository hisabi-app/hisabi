<?php

namespace Tests\Unit\Domains\Category\Services;

use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Category\Models\Category;
use App\Domains\Category\Services\CategoryService;
use App\Domains\Home\Services\HomeService;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CategoryServiceDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_category_keeps_its_brands_and_their_transactions(): void
    {
        $category = Category::factory()->create(['type' => Category::EXPENSES]);
        $other = Category::factory()->create(['type' => Category::EXPENSES]);
        $first = Brand::factory()->create(['name' => 'Sample Bakery', 'category_id' => $category->id]);
        $second = Brand::factory()->create(['name' => 'Sample Florist', 'category_id' => $category->id]);
        $elsewhere = Brand::factory()->create(['category_id' => $other->id]);
        Transaction::factory()->count(2)->create(['brand_id' => $first->id]);
        Transaction::factory()->create(['brand_id' => $second->id]);

        $result = app(CategoryService::class)->delete($category->id);

        $this->assertNull(Category::find($category->id));
        $this->assertNull($first->fresh()->category_id);
        $this->assertNull($second->fresh()->category_id);
        $this->assertSame($other->id, $elsewhere->fresh()->category_id);
        $this->assertSame(3, Transaction::count());
        $this->assertSame(2, Transaction::where('brand_id', $first->id)->count());

        $this->assertTrue($result['category']->is($category));
        $this->assertSame([$first->id, $second->id], $result['brand_ids']);
    }

    public function test_budgets_stop_counting_the_category_but_stay(): void
    {
        $category = Category::factory()->create();
        $kept = Category::factory()->create();
        $budget = Budget::factory()->create();
        $budget->categories()->attach([$category->id, $kept->id]);
        $alone = Budget::factory()->create();
        $alone->categories()->attach($category->id);

        // Read the pivot rows before they're deleted, so we can assert the handler returned exactly them.
        $rowsBeforeDelete = DB::table('budget_category')->where('category_id', $category->id)->orderBy('budget_id')->get()
            ->map(fn ($row) => (array) $row)->all();

        $result = app(CategoryService::class)->delete($category->id);

        $this->assertSame([$kept->id], $budget->fresh()->categories()->pluck('categories.id')->all());
        $this->assertSame(0, $alone->fresh()->categories()->count());
        $this->assertNotNull($alone->fresh());
        $this->assertSame(0, DB::table('budget_category')->where('category_id', $category->id)->count());
        $this->assertSame([$budget->id, $alone->id], $result['budget_ids']);
        $this->assertSame($rowsBeforeDelete, $result['budget_category']);
    }

    public function test_its_brands_show_in_needs_you(): void
    {
        $category = Category::factory()->create();
        $brand = Brand::factory()->create(['category_id' => $category->id]);
        Transaction::factory()->create(['brand_id' => $brand->id]);

        app(CategoryService::class)->delete($category->id);

        $this->assertSame([$brand->id], app(HomeService::class)->uncategorizedBrands()->pluck('id')->all());
    }
}
