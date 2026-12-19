<?php

namespace Tests\Unit\Domains\Brand\Services;

use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Brand\Services\BrandService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Matching SMS merchants to brands, with made-up merchant names.
 */
class BrandMatcherTest extends TestCase
{
    use RefreshDatabase;

    private function matcher(): BrandMatcher
    {
        return app(BrandMatcher::class);
    }

    public function test_an_sms_merchant_goes_to_the_brand_whose_name_it_contains()
    {
        $brand = Brand::factory()->create(['name' => 'Example Mart']);

        $this->assertTrue($brand->is($this->matcher()->matchOrCreate('EXAMPLE MART LLC, DUBAI')));
        $this->assertEquals(1, Brand::count());
    }

    public function test_an_unknown_sms_merchant_becomes_a_new_brand()
    {
        Brand::factory()->create(['name' => 'Example Mart']);

        $brand = $this->matcher()->matchOrCreate('SAMPLE CAFE 12');

        $this->assertEquals('SAMPLE CAFE 12', $brand->name);
        $this->assertEquals(2, Brand::count());
    }

    public function test_the_longest_match_wins_over_the_oldest_brand()
    {
        Brand::factory()->create(['name' => 'Lulu']);
        $laundry = Brand::factory()->create(['name' => 'Laundry']);

        $this->assertTrue($laundry->is($this->matcher()->matchOrCreate('LULU LAUNDRY CO')));
    }

    public function test_on_a_tie_the_oldest_brand_wins()
    {
        $first = Brand::factory()->create(['name' => 'Sample']);
        Brand::factory()->create(['name' => 'Sampl3']);

        $this->assertTrue($first->is($this->matcher()->matchOrCreate('SAMPLE SAMPL3 SHOP')));
    }

    public function test_a_brand_matches_its_aliases()
    {
        Brand::factory()->create(['name' => 'Example']);
        $now = Brand::factory()->create(['name' => 'Example Now', 'aliases' => ['EXAMPLEUFR']]);

        $this->assertTrue($now->is($this->matcher()->matchOrCreate('EXAMPLEUFR DI, Dubai')));
    }

    public function test_an_alias_can_use_a_star_for_any_text_in_between()
    {
        $pharmacy = Brand::factory()->create(['name' => 'Sample Pharmacy', 'aliases' => ['SAMPLE * PHY']]);

        $this->assertTrue($pharmacy->is($this->matcher()->matchOrCreate('1234 SAMPLE 567 PHY')));
        $this->assertNull($this->matcher()->match('SAMPLE MART'));
    }

    public function test_matching_ignores_case()
    {
        $brand = Brand::factory()->create(['name' => 'noon', 'aliases' => ['Noon Minutes']]);

        $this->assertTrue($brand->is($this->matcher()->matchOrCreate('NOON MINUTES LLC')));
    }

    public function test_a_brand_made_by_the_matcher_is_matched_next_time_without_reading_the_brands_again()
    {
        Brand::factory()->create(['name' => 'Example Mart']);
        $this->matcher()->match('WARM UP');

        $queries = $this->countBrandListQueries(function () use (&$first, &$second) {
            $first = $this->matcher()->matchOrCreate('SAMPLE CAFE 12');
            $second = $this->matcher()->matchOrCreate('SAMPLE CAFE 12');
        });

        $this->assertTrue($first->is($second));
        $this->assertEquals(2, Brand::count());
        $this->assertEquals(0, $queries);
    }

    public function test_a_brand_added_through_the_brand_service_is_matched_by_the_next_call()
    {
        $this->assertNull($this->matcher()->match('HARBOR BOOKS DUBAI'));

        $books = app(BrandService::class)->create(['name' => 'Harbor Books']);

        $this->assertTrue($books->is($this->matcher()->match('HARBOR BOOKS DUBAI')));
    }

    public function test_a_renamed_or_re_aliased_brand_is_matched_by_its_new_name()
    {
        $brand = Brand::factory()->create(['name' => 'Old Name']);
        $this->assertTrue($brand->is($this->matcher()->match('OLD NAME 1')));

        app(BrandService::class)->update($brand->id, ['name' => 'New Name', 'aliases' => ['SAMPLE*SHOP']]);

        $this->assertNull($this->matcher()->match('OLD NAME 1'));
        $this->assertTrue($brand->is($this->matcher()->match('NEW NAME 1')));
        $this->assertTrue($brand->is($this->matcher()->match('SAMPLE 9 SHOP')));
    }

    public function test_a_deleted_brand_is_no_longer_matched()
    {
        $brand = Brand::factory()->create(['name' => 'Harbor Books']);
        $this->assertNotNull($this->matcher()->match('HARBOR BOOKS DUBAI'));

        $brand->delete();

        $this->assertNull($this->matcher()->match('HARBOR BOOKS DUBAI'));
    }

    public function test_a_brand_made_in_a_rolled_back_transaction_is_not_matched_afterwards()
    {
        try {
            DB::transaction(function () {
                $this->matcher()->matchOrCreate('SAMPLE CAFE 12');

                throw new RuntimeException('lost the race');
            });
        } catch (RuntimeException) {
        }

        $this->assertEquals(0, Brand::count());
        $this->assertNull($this->matcher()->match('SAMPLE CAFE 12'));
    }

    private function countBrandListQueries(callable $callback): int
    {
        $count = 0;

        DB::listen(function ($query) use (&$count) {
            if (preg_match('/^select \* from "brands" order by "id" asc$/', $query->sql)) {
                $count++;
            }
        });

        $callback();

        return $count;
    }
}
