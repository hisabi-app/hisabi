<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\ListBrands;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * list_brands: brands most used first, with what the Tidy tools need (ids, aliases, category), for any
 * connection that may see.
 */
class ListBrandsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Category $groceries;
    private Category $transport;
    private Brand $cornerShop;
    private Brand $greenBakery;
    private Brand $fuelStop;
    private Brand $newMerchant;

    protected function setUp(): void
    {
        parent::setUp();

        // Reading needs only "See only"
        $this->connect('Claude', ['mcp:read']);

        $this->groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $this->transport = Category::factory()->create(['name' => 'Transport', 'type' => Category::EXPENSES]);

        $this->cornerShop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $this->groceries->id, 'aliases' => ['CRNR SHP']]);
        $this->greenBakery = Brand::factory()->create(['name' => 'Green Bakery', 'category_id' => $this->groceries->id]);
        $this->fuelStop = Brand::factory()->create(['name' => 'Fuel Stop', 'category_id' => $this->transport->id, 'aliases' => ['FUEL * SITE']]);
        $this->newMerchant = Brand::factory()->create(['name' => 'NEW MERCHANT 42', 'category_id' => null]);

        Transaction::factory()->count(3)->create(['brand_id' => $this->fuelStop->id]);
        Transaction::factory()->count(2)->create(['brand_id' => $this->greenBakery->id]);
        Transaction::factory()->count(2)->create(['brand_id' => $this->cornerShop->id]);
        Transaction::factory()->create(['brand_id' => $this->newMerchant->id]);
    }

    public function test_brands_come_most_used_first_with_their_ids_aliases_and_category(): void
    {
        HisabiServer::tool(ListBrands::class, [])
            ->assertOk()
            ->assertStructuredContentPaths([
                'brands' => [
                    ['id' => $this->fuelStop->id, 'name' => 'Fuel Stop', 'aliases' => ['FUEL * SITE'], 'category' => ['id' => $this->transport->id, 'name' => 'Transport'], 'transactions' => 3],
                    // A tie goes by name
                    ['id' => $this->cornerShop->id, 'name' => 'Corner Shop', 'aliases' => ['CRNR SHP'], 'category' => ['id' => $this->groceries->id, 'name' => 'Groceries'], 'transactions' => 2],
                    ['id' => $this->greenBakery->id, 'name' => 'Green Bakery', 'aliases' => [], 'category' => ['id' => $this->groceries->id, 'name' => 'Groceries'], 'transactions' => 2],
                    ['id' => $this->newMerchant->id, 'name' => 'NEW MERCHANT 42', 'aliases' => [], 'category' => null, 'transactions' => 1],
                ],
                'total' => 4,
            ]);
    }

    public function test_it_filters_by_text_in_a_name_or_an_alias_by_category_and_to_brands_without_one(): void
    {
        $ids = fn (array $arguments) => array_column($this->value(HisabiServer::tool(ListBrands::class, $arguments)->assertOk(), 'brands'), 'id');

        $this->assertSame([$this->cornerShop->id], $ids(['text' => 'corner']));
        // An alias, any case
        $this->assertSame([$this->cornerShop->id], $ids(['text' => 'crnr']));
        $this->assertSame([$this->fuelStop->id], $ids(['text' => 'Site']));
        $this->assertSame([], $ids(['text' => 'pharmacy']));

        $this->assertSame([$this->cornerShop->id, $this->greenBakery->id], $ids(['category' => 'groceries']));
        $this->assertSame([$this->newMerchant->id], $ids(['uncategorized' => true]));
        $this->assertSame([$this->greenBakery->id], $ids(['category' => 'Groceries', 'text' => 'bakery']));
    }

    public function test_the_limit_lists_fewer_and_the_total_says_how_many_match(): void
    {
        HisabiServer::tool(ListBrands::class, ['limit' => 2])
            ->assertOk()
            ->assertStructuredContentPath('total', 4)
            ->assertStructuredContentPath('brands', fn (array $brands) => array_column($brands, 'name') === ['Fuel Stop', 'Corner Shop']);
    }

    public function test_it_refuses_what_it_cant_read(): void
    {
        HisabiServer::tool(ListBrands::class, ['category' => 'Groceries', 'uncategorized' => true])
            ->assertHasErrors(['Give a category or uncategorized, not both.']);
        HisabiServer::tool(ListBrands::class, ['category' => 'Pets'])->assertHasErrors(['No category matches "Pets".']);
        HisabiServer::tool(ListBrands::class, ['limit' => 201])->assertHasErrors();
        HisabiServer::tool(ListBrands::class, ['uncategorized' => 'maybe'])->assertHasErrors(['uncategorized is true or false.']);
    }

    public function test_it_reads_brands_their_categories_and_counts_without_a_query_per_brand(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            HisabiServer::tool(ListBrands::class, [])->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $few = $queries();

        Category::factory()->count(5)->create()->each(function (Category $category) {
            Brand::factory()->count(4)->create(['category_id' => $category->id])
                ->each(fn (Brand $brand) => Transaction::factory()->count(2)->create(['brand_id' => $brand->id]));
        });

        $this->assertSame($few, $queries());
    }

    public function test_it_is_read_only_and_there_for_a_connection_that_may_only_see(): void
    {
        HisabiServer::tool(ListBrands::class, [])->assertOk();

        $this->connect('ChatGPT', ['mcp:write']);
        HisabiServer::tool(ListBrands::class, [])->assertNotRegistered();
    }
}
