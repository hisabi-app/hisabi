<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\ListCategories;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * list_categories: every category by the names the other tools take, for any connection that may see.
 */
class ListCategoriesTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Reading needs only "See only"
        $this->connect('Claude', ['mcp:read']);
    }

    public function test_every_category_with_its_type_and_how_many_brands_it_has(): void
    {
        $salary = Category::factory()->create(['name' => 'Salary', 'type' => Category::INCOME]);
        $rainyDay = Category::factory()->create(['name' => 'Rainy Day', 'type' => Category::SAVINGS]);
        $groceries = Category::factory()->create(['name' => 'groceries', 'type' => Category::EXPENSES]);
        $stocks = Category::factory()->create(['name' => 'Stocks', 'type' => Category::INVESTMENT]);
        $dining = Category::factory()->create(['name' => 'Dining', 'type' => Category::EXPENSES]);

        Brand::factory()->count(2)->create(['category_id' => $groceries->id]);
        Brand::factory()->create(['category_id' => $salary->id]);
        // A brand without a category counts in none
        Brand::factory()->create(['category_id' => null]);

        HisabiServer::tool(ListCategories::class, [])
            ->assertOk()
            ->assertStructuredContentPath('categories', [
                ['id' => $dining->id, 'name' => 'Dining', 'type' => 'expenses', 'brands' => 0],
                ['id' => $groceries->id, 'name' => 'groceries', 'type' => 'expenses', 'brands' => 2],
                ['id' => $salary->id, 'name' => 'Salary', 'type' => 'income', 'brands' => 1],
                ['id' => $rainyDay->id, 'name' => 'Rainy Day', 'type' => 'savings', 'brands' => 0],
                ['id' => $stocks->id, 'name' => 'Stocks', 'type' => 'investment', 'brands' => 0],
            ]);
    }

    public function test_no_categories_is_an_empty_list(): void
    {
        HisabiServer::tool(ListCategories::class, [])
            ->assertOk()
            ->assertStructuredContentPath('categories', []);
    }

    public function test_it_reads_the_categories_and_their_brand_counts_in_one_query(): void
    {
        $queries = function (): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            HisabiServer::tool(ListCategories::class, [])->assertOk();
            DB::disableQueryLog();

            return array_column(DB::getQueryLog(), 'query');
        };

        Brand::factory()->create(['category_id' => Category::factory()->create()->id]);
        $few = $queries();

        Category::factory()->count(8)->create()->each(fn (Category $category) => Brand::factory()->count(3)->create(['category_id' => $category->id]));
        $many = $queries();

        // As many queries for nine categories as for one, and the brands counted inside the categories' own
        $this->assertSame(count($few), count($many));
        $this->assertCount(1, array_filter($many, fn (string $query) => str_contains($query, 'brands')));
        $this->assertCount(1, array_filter($many, fn (string $query) => str_contains($query, 'from "categories"')));
    }
}
