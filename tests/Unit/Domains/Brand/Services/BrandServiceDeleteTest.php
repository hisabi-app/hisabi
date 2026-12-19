<?php

namespace Tests\Unit\Domains\Brand\Services;

use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Brand\Services\BrandService;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrandServiceDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_brand_keeps_its_transactions_without_a_brand(): void
    {
        $category = Category::factory()->create(['type' => Category::EXPENSES]);
        $brand = Brand::factory()->create(['name' => 'Sample Bakery', 'category_id' => $category->id]);
        $other = Brand::factory()->create(['name' => 'Sample Florist', 'category_id' => $category->id]);
        $first = Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 12.5]);
        $second = Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 7]);
        $untouched = Transaction::factory()->create(['brand_id' => $other->id, 'amount' => 30]);

        $result = app(BrandService::class)->delete($brand->id);

        $this->assertNull(Brand::find($brand->id));
        $this->assertSame(3, Transaction::count());
        $this->assertNull($first->fresh()->brand_id);
        $this->assertNull($second->fresh()->brand_id);
        $this->assertSame($other->id, $untouched->fresh()->brand_id);

        $this->assertTrue($result['brand']->is($brand));
        $this->assertSame('Sample Bakery', $result['brand']->name);
        $this->assertSame([$first->id, $second->id], $result['transaction_ids']);
    }

    public function test_the_category_stays(): void
    {
        $category = Category::factory()->create();
        $brand = Brand::factory()->create(['category_id' => $category->id]);

        app(BrandService::class)->delete($brand->id);

        $this->assertNotNull($category->fresh());
    }

    public function test_the_matcher_stops_matching_a_deleted_brand(): void
    {
        $brand = Brand::factory()->create(['name' => 'Sample Bakery']);
        $this->assertTrue(app(BrandMatcher::class)->match('SAMPLE BAKERY 12')->is($brand));

        app(BrandService::class)->delete($brand->id);

        $this->assertNull(app(BrandMatcher::class)->match('SAMPLE BAKERY 12'));
    }

    public function test_an_unknown_brand_changes_nothing(): void
    {
        $brand = Brand::factory()->create();
        Transaction::factory()->create(['brand_id' => $brand->id]);

        try {
            app(BrandService::class)->delete(999);
            $this->fail('Expected the brand not to be found.');
        } catch (ModelNotFoundException) {
            $this->assertSame(1, Transaction::where('brand_id', $brand->id)->count());
        }
    }
}
