<?php

namespace Tests\Unit\Domains\Brand\Services;

use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Brand\Services\BrandService;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class BrandServiceMergeTest extends TestCase
{
    use RefreshDatabase;

    private BrandService $service;
    private Category $fuel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new BrandService();
        $this->fuel = Category::factory()->create(['name' => 'Fuel', 'type' => Category::EXPENSES]);
    }

    public function test_it_moves_every_transaction_to_the_kept_brand_and_removes_the_others(): void
    {
        $keep = Brand::factory()->create(['name' => 'Fuelco', 'category_id' => $this->fuel->id]);
        $branch = Brand::factory()->create(['name' => 'FUELCO SITE 12', 'category_id' => $this->fuel->id]);
        $other = Brand::factory()->create(['name' => 'GASSTOP 44', 'category_id' => null]);
        Transaction::factory()->create(['brand_id' => $keep->id, 'amount' => 100]);
        $moved = collect([
            Transaction::factory()->create(['brand_id' => $branch->id, 'amount' => 40.25]),
            Transaction::factory()->create(['brand_id' => $branch->id, 'amount' => 10]),
            Transaction::factory()->create(['brand_id' => $other->id, 'amount' => 5.5]),
        ]);

        $result = $this->service->merge($keep->id, [$branch->id, $other->id]);

        $this->assertSame(4, Transaction::count());
        $this->assertSame(4, Transaction::where('brand_id', $keep->id)->count());
        $this->assertEqualsWithDelta(155.75, (float) Transaction::where('brand_id', $keep->id)->sum('amount'), 0.001);
        $this->assertSame($moved->pluck('id')->all(), $result['moved_transaction_ids']);
        $this->assertNull(Brand::find($branch->id));
        $this->assertNull(Brand::find($other->id));
        $this->assertTrue($result['kept']->is($keep));
    }

    public function test_the_removed_brands_names_and_aliases_become_aliases_of_the_kept_brand(): void
    {
        $keep = Brand::factory()->create(['name' => 'Fuelco', 'aliases' => ['FLCO'], 'category_id' => $this->fuel->id]);
        $branch = Brand::factory()->create(['name' => 'FUELCO SITE 12']);
        $other = Brand::factory()->create(['name' => 'GASSTOP 44', 'aliases' => ['GAS * STOP', 'flco']]);

        $result = $this->service->merge($keep->id, [$branch->id, $other->id]);

        // FUELCO SITE 12 already lands on Fuelco, and flco is already an alias
        $this->assertSame(['FLCO', 'GASSTOP 44', 'GAS * STOP'], $keep->fresh()->aliases);
        $this->assertSame(['GASSTOP 44', 'GAS * STOP'], $result['added_aliases']);
        $this->assertSame(['FLCO'], $result['kept_aliases_before']);

        $this->assertTrue(app(BrandMatcher::class)->match('GASSTOP 44 MAIN RD')->is($keep));
        $this->assertTrue(app(BrandMatcher::class)->match('GAS N STOP 9')->is($keep));
        $this->assertTrue(app(BrandMatcher::class)->match('FUELCO SITE 77')->is($keep));
    }

    public function test_the_matcher_stops_matching_the_removed_brands_in_the_same_request(): void
    {
        // The older branch wins ties, and the kept brand already has its name as an alias, so the merge saves nothing
        $branch = Brand::factory()->create(['name' => 'FUELCO SITE 12']);
        $keep = Brand::factory()->create(['name' => 'Fuelco', 'aliases' => ['FUELCO SITE 12'], 'category_id' => $this->fuel->id]);

        // The matcher has read the brand list before the merge
        $this->assertTrue(app(BrandMatcher::class)->match('FUELCO SITE 12 NORTH')->is($branch));

        $this->service->merge($keep->id, [$branch->id]);

        $this->assertTrue(app(BrandMatcher::class)->match('FUELCO SITE 12 NORTH')->is($keep));
    }

    public function test_it_reports_what_it_removed_so_it_can_be_put_back(): void
    {
        $other = Category::factory()->create(['name' => 'Car', 'type' => Category::EXPENSES]);
        $keep = Brand::factory()->create(['name' => 'Fuelco', 'category_id' => $this->fuel->id]);
        $removed = Brand::factory()->create(['name' => 'GASSTOP 44', 'aliases' => ['GAS * STOP'], 'category_id' => $other->id]);

        $result = $this->service->merge($keep->id, [$removed->id]);

        $this->assertSame([[
            'id' => $removed->id,
            'name' => 'GASSTOP 44',
            'aliases' => ['GAS * STOP'],
            'category_id' => $other->id,
            'created_at' => $removed->created_at->toDateTimeString(),
        ]], $result['removed']);
        $this->assertNull($result['kept_aliases_before']);
    }

    public function test_it_refuses_an_empty_list(): void
    {
        $keep = Brand::factory()->create();

        $this->expectException(InvalidArgumentException::class);

        $this->service->merge($keep->id, []);
    }

    public function test_it_refuses_to_merge_a_brand_into_itself(): void
    {
        $keep = Brand::factory()->create();
        $other = Brand::factory()->create();
        Transaction::factory()->create(['brand_id' => $other->id]);

        try {
            $this->service->merge($keep->id, [$other->id, $keep->id]);
            $this->fail('Merging a brand into itself should be refused');
        } catch (InvalidArgumentException) {
            $this->assertNotNull(Brand::find($other->id));
            $this->assertSame(1, Transaction::where('brand_id', $other->id)->count());
        }
    }

    public function test_it_refuses_unknown_brands_and_changes_nothing(): void
    {
        $keep = Brand::factory()->create();
        $other = Brand::factory()->create(['name' => 'GASSTOP 44']);
        Transaction::factory()->create(['brand_id' => $other->id]);

        try {
            $this->service->merge($keep->id, [$other->id, 999999]);
            $this->fail('Merging an unknown brand should be refused');
        } catch (ModelNotFoundException) {
            $this->assertNotNull(Brand::find($other->id));
            $this->assertSame(1, Transaction::where('brand_id', $other->id)->count());
            $this->assertNull($keep->fresh()->aliases);
        }

        $this->expectException(ModelNotFoundException::class);

        $this->service->merge(999999, [$other->id]);
    }
}
