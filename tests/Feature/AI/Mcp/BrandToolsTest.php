<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\CategorizeBrands;
use App\Domains\AI\Mcp\Tools\ConfirmDelete;
use App\Domains\AI\Mcp\Tools\DeleteBrand;
use App\Domains\AI\Mcp\Tools\ListChanges;
use App\Domains\AI\Mcp\Tools\MergeBrands;
use App\Domains\AI\Mcp\Tools\UndoChange;
use App\Domains\AI\Mcp\Tools\UpdateBrand;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Tests\TestCase;

/**
 * Tidying brands from an AI app: putting them in categories, renaming them and changing their aliases, merging
 * a merchant's branches into one brand and deleting one (merges and deletes in two steps), each logged as a
 * change named after the app and undone exactly.
 */
class BrandToolsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Client $claude;
    private Category $groceries;
    private Category $transport;
    private Brand $cornerShop;
    private Brand $groceryOthers;
    private Brand $transportOthers;
    private Brand $fuelStop;
    private Brand $fuelSite7;
    private Brand $fuelSite12;
    private Brand $bakery;
    private Brand $noodles;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->claude = $this->connect('Claude');
        $this->groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $this->transport = Category::factory()->create(['name' => 'Transport', 'type' => Category::EXPENSES]);

        $this->cornerShop = $this->brand('Corner Shop', $this->groceries, ['CRNR SHP'], 2);
        $this->groceryOthers = $this->brand('Others', $this->groceries, null, 1);
        $this->transportOthers = $this->brand('Others', $this->transport, null, 1);
        $this->fuelStop = $this->brand('Fuel Stop', $this->transport, ['FUEL STP'], 2);
        $this->fuelSite7 = $this->brand('FUEL SITE 7', $this->transport, ['FUELSITE7'], 1);
        $this->fuelSite12 = $this->brand('FUEL SITE 12', $this->groceries, null, 2);
        // New SMS merchants, waiting in Needs you for a category
        $this->bakery = $this->brand('GREEN BAKERY LLC', null, null, 2);
        $this->noodles = $this->brand('NOODLE BAR 3', null, null, 1);

        // Every change below happens later than the rows were made, so undo is seen to put the old timestamps back
        $this->travel(5)->minutes();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // categorize_brands

    public function test_it_puts_brands_without_a_category_in_one(): void
    {
        $response = HisabiServer::tool(CategorizeBrands::class, ['category' => 'groceries', 'ids' => [$this->bakery->id], 'brands' => ['noodle bar 3', 'Corner Shop']])
            ->assertOk()
            ->assertStructuredContentPaths([
                'category' => ['id' => $this->groceries->id, 'name' => 'Groceries', 'type' => 'expenses'],
                'put' => [['id' => $this->bakery->id, 'name' => 'GREEN BAKERY LLC'], ['id' => $this->noodles->id, 'name' => 'NOODLE BAR 3']],
                // Already there: nothing to change
                'already' => [['id' => $this->cornerShop->id, 'name' => 'Corner Shop']],
                'changed' => true,
                'change.summary' => 'Put 2 brands in Groceries',
            ]);

        $this->assertSame($this->groceries->id, (int) $this->bakery->fresh()->category_id);
        $this->assertSame($this->groceries->id, (int) $this->noodles->fresh()->category_id);

        $change = $this->lastChange();
        $this->assertSame('Put 2 brands in Groceries', $change->description);
        $this->assertSame('Claude', $change->getProperty('app'));
        $this->assertSame($this->value($response, 'change.group'), $change->getProperty('group'));

        HisabiServer::tool(ListChanges::class, [])->assertOk()->assertStructuredContentPath('changes.0.summary', 'Put 2 brands in Groceries');
    }

    public function test_one_brand_is_named_in_the_summary_and_one_already_there_changes_nothing(): void
    {
        HisabiServer::tool(CategorizeBrands::class, ['category' => 'Transport', 'brands' => ['GREEN BAKERY LLC']])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Put GREEN BAKERY LLC in Transport');

        HisabiServer::tool(CategorizeBrands::class, ['category' => 'Transport', 'ids' => [$this->bakery->id]])
            ->assertOk()
            ->assertStructuredContentPaths(['changed' => false, 'put' => []])
            ->assertStructuredContentMissingPath('change');

        $this->assertCount(1, app(ChangeLog::class)->latest());
    }

    public function test_categorize_brands_refuses_what_it_cant_tell_and_never_makes_a_brand(): void
    {
        $before = $this->snapshot();

        foreach ([
            [['ids' => [$this->bakery->id]], 'Give the category to put the brands in'],
            [['category' => 'Groceries'], 'Give the brands to put in Groceries'],
            [['category' => 'Groceries', 'ids' => []], 'Give the brands to put in Groceries'],
            [['category' => 'Pets', 'ids' => [$this->bakery->id]], 'No category matches "Pets".'],
            [['category' => 'Groceries', 'ids' => [999]], 'No brand has id 999. list_brands gives the ids.'],
            [['category' => 'Groceries', 'ids' => ['one']], 'Each id is a whole number'],
            [['category' => 'Groceries', 'ids' => $this->bakery->id], 'Give the ids as a list'],
            // A name is never made into a new brand
            [['category' => 'Groceries', 'brands' => ['Pet Palace']], 'No brand matches "Pet Palace".'],
            // "Others" is in both categories: only its id says which
            [['category' => 'Groceries', 'brands' => ['others']], "2 brands are named Others (ids {$this->groceryOthers->id} and {$this->transportOthers->id}); give the id."],
            [['category' => 'Groceries', 'ids' => range(1, 101)], 'At most 100 brands at once.'],
        ] as [$arguments, $error]) {
            HisabiServer::tool(CategorizeBrands::class, $arguments)->assertHasErrors([$error]);
        }

        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
    }

    public function test_undoing_categorize_brands_puts_back_exactly_what_was_there(): void
    {
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(CategorizeBrands::class, ['category' => 'Transport', 'ids' => [$this->bakery->id, $this->noodles->id, $this->cornerShop->id]])->assertOk(), 'change.group');
        $this->assertSame($this->transport->id, (int) $this->cornerShop->fresh()->category_id);

        HisabiServer::tool(UndoChange::class, ['group' => $group])
            ->assertOk()
            ->assertStructuredContentPath('undone.summary', 'Put 3 brands in Transport');

        $this->assertEquals($before, $this->snapshot());
    }

    // update_brand

    public function test_it_renames_a_brand_to_a_clean_name(): void
    {
        HisabiServer::tool(UpdateBrand::class, ['id' => $this->bakery->id, 'name' => 'Green Bakery'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'brand' => ['id' => $this->bakery->id, 'name' => 'Green Bakery', 'aliases' => [], 'category' => null],
                'changed' => true,
                'change.summary' => 'Renamed GREEN BAKERY LLC to Green Bakery',
            ])
            // Its SMS still find it: the new name is inside the old one
            ->assertStructuredContentMissingPath('note');

        $this->assertSame('Green Bakery', $this->bakery->fresh()->name);
        $this->assertSame('Renamed GREEN BAKERY LLC to Green Bakery', $this->lastChange()->description);
        $this->assertSame('Claude', $this->lastChange()->getProperty('app'));
    }

    public function test_a_rename_its_sms_no_longer_match_says_so_unless_an_alias_covers_them(): void
    {
        $pharmacy = $this->brand('1462 LIFE 135 PHY', $this->groceries, null, 1);

        HisabiServer::tool(UpdateBrand::class, ['id' => $pharmacy->id, 'name' => 'Life Pharmacy'])
            ->assertOk()
            ->assertStructuredContentPath('note', fn (string $note) => str_contains($note, '"1462 LIFE 135 PHY" no longer matches Life Pharmacy'));

        $other = $this->brand('1485 CARE 138 PHY', $this->groceries, null, 1);

        HisabiServer::tool(UpdateBrand::class, ['id' => $other->id, 'name' => 'Care Pharmacy', 'add_aliases' => ['CARE * PHY']])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Renamed 1485 CARE 138 PHY to Care Pharmacy; Care Pharmacy now also matches CARE * PHY')
            ->assertStructuredContentMissingPath('note');

        $this->assertTrue(app(BrandMatcher::class)->match('1490 CARE 140 PHY')?->is($other));
    }

    public function test_it_adds_and_removes_aliases_without_touching_the_others(): void
    {
        HisabiServer::tool(UpdateBrand::class, ['brand' => 'Corner Shop', 'add_aliases' => [' CORNER SHP ', 'crnr shp']])
            ->assertOk()
            ->assertStructuredContentPaths([
                // One it already had (any case) isn't added twice
                'brand.aliases' => ['CRNR SHP', 'CORNER SHP'],
                'change.summary' => 'Corner Shop now also matches CORNER SHP',
            ]);

        HisabiServer::tool(UpdateBrand::class, ['id' => $this->cornerShop->id, 'remove_aliases' => ['crnr shp'], 'add_aliases' => ['CORNER * DXB']])
            ->assertOk()
            ->assertStructuredContentPaths([
                'brand.aliases' => ['CORNER SHP', 'CORNER * DXB'],
                'change.summary' => 'Corner Shop now also matches CORNER * DXB; Corner Shop no longer matches CRNR SHP',
            ]);

        HisabiServer::tool(UpdateBrand::class, ['id' => $this->cornerShop->id, 'remove_aliases' => ['CORNER SHP', 'CORNER * DXB']])
            ->assertOk()
            ->assertStructuredContentPath('brand.aliases', []);
        $this->assertNull($this->cornerShop->fresh()->aliases);
    }

    public function test_it_moves_a_brand_to_another_category(): void
    {
        HisabiServer::tool(UpdateBrand::class, ['id' => $this->fuelSite12->id, 'category' => 'transport'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'brand.category' => ['id' => $this->transport->id, 'name' => 'Transport'],
                'change.summary' => 'Moved FUEL SITE 12 to Transport',
            ]);

        HisabiServer::tool(UpdateBrand::class, ['id' => $this->fuelSite12->id, 'category' => 'Transport', 'name' => 'FUEL SITE 12'])
            ->assertOk()
            ->assertStructuredContentPath('changed', false)
            ->assertStructuredContentMissingPath('change');
    }

    public function test_update_brand_refuses_names_and_aliases_that_would_catch_other_merchants(): void
    {
        $full = $this->brand('Pet Palace', $this->groceries, array_map(fn ($i) => "PET PALACE {$i}", range(1, 50)), 0);
        $before = $this->snapshot();

        foreach ([
            [[], 'Give the brand\'s name, or its id from list_brands.'],
            [['id' => 999, 'name' => 'Green Bakery'], 'No brand has id 999.'],
            [['brand' => 'Pet Shop', 'name' => 'Pet Store'], 'No brand matches "Pet Shop".'],
            [['id' => $this->bakery->id], 'Give at least one of name, add_aliases, remove_aliases or category to change.'],
            [['id' => $this->bakery->id, 'category' => 'Pets'], 'No category matches "Pets".'],
            // Names
            [['id' => $this->bakery->id, 'name' => 'GB'], '"GB" is too short for a brand name'],
            [['id' => $this->bakery->id, 'name' => 'Green * Bakery'], 'A brand name can\'t contain "*"'],
            [['id' => $this->bakery->id, 'name' => 'corner shop'], "Another brand is already named Corner Shop (id {$this->cornerShop->id}); merge_brands makes them one."],
            [['id' => $this->fuelSite7->id, 'name' => 'Fuel Site'], "\"Fuel Site\" would also catch the SMS of FUEL SITE 12 (id {$this->fuelSite12->id})"],
            [['id' => $this->groceryOthers->id, 'name' => 'Other Groceries'], 'is the catch-all brand of Groceries, which holds its odd merchants; it can\'t be renamed.'],
            [['id' => $this->bakery->id, 'name' => 'others'], '"Others" is the name of each category\'s catch-all brand'],
            [['id' => $this->bakery->id, 'name' => Str::repeat('A', 256)], 'The name is too long'],
            // Aliases
            [['id' => $this->bakery->id, 'add_aliases' => ['GB']], '"GB" is too short for an alias'],
            [['id' => $this->bakery->id, 'add_aliases' => ['G * B']], '"G * B" is too short for an alias'],
            // A wildcard can't spread 3 letters across pieces that never sit together in the SMS
            [['id' => $this->bakery->id, 'add_aliases' => ['AL * CO']], '"AL * CO" is too short for an alias'],
            [['id' => $this->bakery->id, 'add_aliases' => ['A * B * C']], '"A * B * C" is too short for an alias'],
            [['id' => $this->bakery->id, 'add_aliases' => ["AL\t*\tCO"]], 'is too short for an alias'],
            [['id' => $this->bakery->id, 'add_aliases' => ['---']], '"---" is too short for an alias'],
            [['id' => $this->bakery->id, 'add_aliases' => ['* *']], '"* *" is only wildcards'],
            [['id' => $this->bakery->id, 'add_aliases' => ['GREEN, BAKERY']], 'has a comma'],
            [['id' => $this->bakery->id, 'add_aliases' => [Str::repeat('B', 101)]], 'An alias is too long; 100 characters at most.'],
            [['id' => $this->bakery->id, 'add_aliases' => ['crnr shp']], "\"crnr shp\" already matches Corner Shop (id {$this->cornerShop->id}); to make them one brand, use merge_brands."],
            // Generic enough to be found inside other brands' own names: it would go on to catch their SMS too
            [['id' => $this->cornerShop->id, 'add_aliases' => ['BAKERY']], "\"BAKERY\" would also catch the SMS of GREEN BAKERY LLC (id {$this->bakery->id}), whose name or alias contains it."],
            [['id' => $this->fuelStop->id, 'add_aliases' => ['FUEL SITE']], "\"FUEL SITE\" would also catch the SMS of FUEL SITE 7 (id {$this->fuelSite7->id}) and FUEL SITE 12 (id {$this->fuelSite12->id}), whose name or alias contains it."],
            [['id' => $this->bakery->id, 'add_aliases' => 'GRN BAKERY'], 'Give aliases as a list of text'],
            [['id' => $this->bakery->id, 'remove_aliases' => ['GRN BAKERY']], 'GREEN BAKERY LLC has no alias "GRN BAKERY". It has none.'],
            [['id' => $this->cornerShop->id, 'remove_aliases' => ['CORNER']], 'Corner Shop has no alias "CORNER". Its aliases: CRNR SHP.'],
            [['id' => $this->cornerShop->id, 'remove_aliases' => ['CRNR SHP'], 'add_aliases' => ['crnr shp']], 'is both added and removed'],
            [['id' => $full->id, 'add_aliases' => ['PETPALACE']], 'Pet Palace would have 51 aliases, more than the 50 the brand dialog can save.'],
        ] as [$arguments, $error]) {
            HisabiServer::tool(UpdateBrand::class, $arguments)->assertHasErrors([$error]);
        }

        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
    }

    public function test_update_brand_accepts_an_alias_no_other_brand_contains(): void
    {
        HisabiServer::tool(UpdateBrand::class, ['id' => $this->cornerShop->id, 'add_aliases' => ['CRNRSHPDXB']])
            ->assertOk()
            ->assertStructuredContentPath('brand.aliases', ['CRNR SHP', 'CRNRSHPDXB']);
    }

    public function test_undoing_a_rename_with_new_aliases_and_category_puts_back_exactly_what_was_there(): void
    {
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(UpdateBrand::class, [
            'id' => $this->fuelSite7->id,
            'name' => 'Fuel Site Seven',
            'add_aliases' => ['FUEL SITE 7 DXB'],
            'remove_aliases' => ['FUELSITE7'],
            'category' => 'Groceries',
        ])->assertOk(), 'change.group');

        $this->assertSame('Renamed FUEL SITE 7 to Fuel Site Seven; Fuel Site Seven now also matches FUEL SITE 7 DXB; Fuel Site Seven no longer matches FUELSITE7; Moved Fuel Site Seven to Groceries', $this->lastChange()->description);

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    // merge_brands

    public function test_merge_brands_changes_nothing_and_says_what_would_happen(): void
    {
        $before = $this->snapshot();

        $response = HisabiServer::tool(MergeBrands::class, ['keep' => 'Fuel Stop', 'ids' => [$this->fuelSite7->id], 'brands' => ['FUEL SITE 12']])
            ->assertOk()
            ->assertStructuredContentPaths([
                'would_merge' => 'FUEL SITE 7 and FUEL SITE 12 into Fuel Stop, moving 3 transactions; those from Groceries will count in Transport',
                'keep' => ['id' => $this->fuelStop->id, 'name' => 'Fuel Stop', 'aliases' => ['FUEL STP'], 'category' => ['id' => $this->transport->id, 'name' => 'Transport'], 'transactions' => 2],
                'remove' => [
                    ['id' => $this->fuelSite7->id, 'name' => 'FUEL SITE 7', 'aliases' => ['FUELSITE7'], 'category' => ['id' => $this->transport->id, 'name' => 'Transport'], 'transactions' => 1],
                    ['id' => $this->fuelSite12->id, 'name' => 'FUEL SITE 12', 'aliases' => [], 'category' => ['id' => $this->groceries->id, 'name' => 'Groceries'], 'transactions' => 2],
                ],
                'transactions_moving' => 3,
                'adds_aliases' => ['FUEL SITE 7', 'FUELSITE7', 'FUEL SITE 12'],
                'expires_at' => now()->addMinutes(10)->toIso8601String(),
            ])
            ->assertStructuredContentPath('next', fn (string $next) => str_contains($next, 'Ask the person'));

        $this->assertTrue(Str::isUuid($this->value($response, 'confirmation_id')));
        // Worked out by the service and rolled back: nothing moved, nothing went, and the matcher still finds the brands
        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
        $this->assertTrue(app(BrandMatcher::class)->match('FUEL SITE 12 DXB')?->is($this->fuelSite12));
    }

    public function test_confirming_a_merge_moves_the_transactions_and_removes_the_brands(): void
    {
        $moving = Transaction::query()->whereIn('brand_id', [$this->fuelSite7->id, $this->fuelSite12->id])->pluck('id')->sort()->values()->all();
        $confirmation = $this->askToMerge($this->fuelStop, [$this->fuelSite7, $this->fuelSite12]);

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertOk()
            ->assertStructuredContentPaths([
                'deleted' => 'FUEL SITE 7 and FUEL SITE 12 into Fuel Stop, moving 3 transactions; those from Groceries will count in Transport',
                'change.summary' => 'Merged 2 brands into Fuel Stop (3 transactions)',
            ]);

        $this->assertNull(Brand::find($this->fuelSite7->id));
        $this->assertNull(Brand::find($this->fuelSite12->id));
        $this->assertSame($moving, Transaction::query()->where('brand_id', $this->fuelStop->id)->whereIn('id', $moving)->pluck('id')->sort()->values()->all());
        $this->assertSame(['FUEL STP', 'FUEL SITE 7', 'FUELSITE7', 'FUEL SITE 12'], $this->fuelStop->fresh()->aliases);
        $this->assertSame('Merged 2 brands into Fuel Stop (3 transactions)', $this->lastChange()->description);
        $this->assertSame('Claude', $this->lastChange()->getProperty('app'));

        // Used once
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])->assertHasErrors(['That confirmation id is unknown']);
    }

    public function test_one_brand_merged_is_named_in_the_summary(): void
    {
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToMerge($this->fuelStop, [$this->fuelSite7])])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Merged FUEL SITE 7 into Fuel Stop (1 transaction)');
    }

    public function test_undoing_a_merge_brings_the_brands_back_with_their_transactions_and_the_kept_brands_aliases(): void
    {
        $before = $this->snapshot();

        $group = $this->value(
            HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToMerge($this->fuelStop, [$this->fuelSite7, $this->fuelSite12])])->assertOk(),
            'change.group'
        );
        $this->assertNotEquals($before, $this->snapshot());

        HisabiServer::tool(UndoChange::class, ['group' => $group])
            ->assertOk()
            ->assertStructuredContentPath('undone.summary', 'Merged 2 brands into Fuel Stop (3 transactions)');

        // The brands with their ids, each transaction on its own brand, and Fuel Stop with only its own alias
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_undoing_a_merge_refuses_once_a_moved_transaction_has_changed(): void
    {
        $moved = Transaction::query()->where('brand_id', $this->fuelSite7->id)->sole();
        $group = $this->value(
            HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToMerge($this->fuelStop, [$this->fuelSite7])])->assertOk(),
            'change.group'
        );

        // Moved again in the app afterwards
        $moved->update(['brand_id' => $this->cornerShop->id]);
        $after = $this->snapshot();

        HisabiServer::tool(UndoChange::class, ['group' => $group])
            ->assertHasErrors(["That change can't be undone: Transaction {$moved->id} has been changed since."]);

        $this->assertEquals($after, $this->snapshot());
    }

    public function test_merge_brands_refuses_others_itself_unknown_brands_and_too_many_aliases(): void
    {
        $full = $this->brand('Pet Palace', $this->groceries, array_map(fn ($i) => "PET PALACE {$i}", range(1, 50)), 0);
        $petStore = $this->brand('PET STORE 9', $this->groceries, null, 1);
        $before = $this->snapshot();

        foreach ([
            [['keep_id' => $this->fuelStop->id, 'ids' => [$this->transportOthers->id]], '"Others" is a catch-all brand and can\'t be merged.'],
            [['keep_id' => $this->groceryOthers->id, 'ids' => [$this->cornerShop->id]], '"Others" is a catch-all brand and can\'t be merged.'],
            [['keep_id' => $this->fuelStop->id, 'ids' => [$this->fuelStop->id]], 'A brand can\'t be merged into itself.'],
            [['keep_id' => $this->fuelStop->id, 'ids' => [999]], 'No brand has id 999.'],
            [['keep_id' => 999, 'ids' => [$this->fuelSite7->id]], 'No brand has id 999.'],
            [['keep' => 'Fuel Station', 'ids' => [$this->fuelSite7->id]], 'No brand matches "Fuel Station".'],
            [['keep_id' => $this->fuelStop->id], 'Give the brands to fold into Fuel Stop'],
            [['ids' => [$this->fuelSite7->id]], 'Give the brand\'s name, or its id from list_brands.'],
            [['keep_id' => $full->id, 'ids' => [$petStore->id]], 'Merging would give "Pet Palace" 51 aliases, more than the 50'],
        ] as [$arguments, $error]) {
            HisabiServer::tool(MergeBrands::class, $arguments)->assertHasErrors([$error]);
        }

        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
    }

    public function test_confirming_a_merge_refuses_brands_that_changed_or_went_since_they_were_described(): void
    {
        $confirmation = $this->askToMerge($this->fuelStop, [$this->fuelSite7]);

        // A new SMS lands on the brand before the person agreed
        Transaction::factory()->create(['brand_id' => $this->fuelSite7->id, 'amount' => 30]);

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertHasErrors(["Those brands have changed since: it's now FUEL SITE 7 into Fuel Stop, moving 2 transactions."]);
        $this->assertNotNull($this->fuelSite7->fresh());

        $confirmation = $this->askToMerge($this->fuelStop, [$this->fuelSite7]);
        Transaction::query()->where('brand_id', $this->fuelSite7->id)->delete();
        $this->fuelSite7->delete();

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])->assertHasErrors(['A brand to merge has been deleted since.']);
        $this->assertNull($this->lastChange());
    }

    // delete_brand

    public function test_delete_brand_changes_nothing_and_says_what_its_transactions_are_left_with(): void
    {
        $before = $this->snapshot();

        $response = HisabiServer::tool(DeleteBrand::class, ['brand' => 'corner shop'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'would_delete' => 'the brand Corner Shop in Groceries, with 2 transactions',
                'brand' => ['id' => $this->cornerShop->id, 'name' => 'Corner Shop', 'aliases' => ['CRNR SHP'], 'category' => ['id' => $this->groceries->id, 'name' => 'Groceries'], 'transactions' => 2],
                'leaves' => 'Its 2 transactions stay, with no brand: Needs you lists them as "No brand", and they count in no total until they get one.',
            ]);

        $this->assertTrue(Str::isUuid($this->value($response, 'confirmation_id')));
        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
    }

    public function test_confirming_a_brand_delete_leaves_its_transactions_with_no_brand(): void
    {
        $transactions = Transaction::query()->where('brand_id', $this->cornerShop->id)->pluck('id')->all();

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($this->cornerShop)])
            ->assertOk()
            ->assertStructuredContentPaths([
                'deleted' => 'the brand Corner Shop in Groceries, with 2 transactions',
                'change.summary' => 'Deleted the brand Corner Shop (2 transactions now have no brand)',
            ]);

        $this->assertNull(Brand::find($this->cornerShop->id));
        $this->assertSame(2, Transaction::query()->whereIn('id', $transactions)->whereNull('brand_id')->count());
        $this->assertSame('Deleted the brand Corner Shop (2 transactions now have no brand)', $this->lastChange()->description);

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($this->noodles)])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Deleted the brand NOODLE BAR 3 (1 transaction now has no brand)');
    }

    public function test_undoing_a_brand_delete_brings_it_back_with_its_transactions(): void
    {
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($this->cornerShop)])->assertOk(), 'change.group');
        $this->assertNull(Brand::find($this->cornerShop->id));

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_undoing_a_brand_delete_refuses_once_one_of_its_transactions_has_a_brand_again(): void
    {
        $transaction = Transaction::query()->where('brand_id', $this->cornerShop->id)->first();
        $group = $this->value(HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($this->cornerShop)])->assertOk(), 'change.group');

        // The owner picks a brand for it in Needs you
        $transaction->update(['brand_id' => $this->bakery->id]);

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertHasErrors(["Transaction {$transaction->id} has been changed since."]);
        $this->assertNull(Brand::find($this->cornerShop->id));
    }

    public function test_delete_brand_refuses_others_and_what_it_cant_find(): void
    {
        HisabiServer::tool(DeleteBrand::class, ['id' => $this->groceryOthers->id])
            ->assertHasErrors(["Others (id {$this->groceryOthers->id}) is the catch-all brand of Groceries, which holds its odd merchants; it can't be deleted."]);
        HisabiServer::tool(DeleteBrand::class, ['brand' => 'Others'])->assertHasErrors(['2 brands are named Others']);
        HisabiServer::tool(DeleteBrand::class, ['id' => 999])->assertHasErrors(['No brand has id 999.']);
        HisabiServer::tool(DeleteBrand::class, [])->assertHasErrors(['Give the brand\'s name, or its id from list_brands.']);

        $this->assertNotNull($this->groceryOthers->fresh());
    }

    public function test_confirming_a_brand_delete_refuses_a_brand_that_changed_since(): void
    {
        $confirmation = $this->askToDelete($this->cornerShop);
        $this->cornerShop->update(['category_id' => $this->transport->id]);

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertHasErrors(["That brand has changed since: it's now the brand Corner Shop in Transport, with 2 transactions."]);
        $this->assertNotNull($this->cornerShop->fresh());
        $this->assertNull($this->lastChange());
    }

    // Confirmations and access

    public function test_a_confirmation_only_ever_does_its_own_kind_for_its_own_app(): void
    {
        // A brand and a category with the same id: a brand delete's id never deletes the category, nor the other way
        $pets = Category::factory()->create(['id' => 900, 'name' => 'Pets', 'type' => Category::EXPENSES]);
        $petCorner = Brand::factory()->create(['id' => 900, 'name' => 'Pet Corner', 'category_id' => $this->groceries->id]);

        $brandDelete = $this->askToDelete($petCorner);
        $merge = $this->askToMerge($this->fuelStop, [$this->fuelSite7]);

        // Another app can't use either
        $this->connect('ChatGPT');
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $brandDelete])->assertHasErrors(['That confirmation id is unknown']);
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $merge])->assertHasErrors(['That confirmation id is unknown']);
        $this->assertNotNull($petCorner->fresh());
        $this->assertNotNull($this->fuelSite7->fresh());

        $this->actAs($this->claude);
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $brandDelete])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Deleted the brand Pet Corner');
        $this->assertNull(Brand::find(900));
        $this->assertNotNull(Category::find(900));

        // A merge's id merges: it never deletes the brand it keeps
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $merge])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Merged FUEL SITE 7 into Fuel Stop (1 transaction)');
        $this->assertNotNull($this->fuelStop->fresh());
        $this->assertNull($this->fuelSite7->fresh());
        $this->assertSame('Pets', $pets->fresh()->name);
    }

    public function test_a_connection_that_may_only_see_has_no_tidy_tools(): void
    {
        $this->actAs($this->claude, ['mcp:read']);
        $before = $this->snapshot();

        HisabiServer::tool(CategorizeBrands::class, ['category' => 'Groceries', 'ids' => [$this->bakery->id]])->assertNotRegistered();
        HisabiServer::tool(UpdateBrand::class, ['id' => $this->bakery->id, 'name' => 'Green Bakery'])->assertNotRegistered();
        HisabiServer::tool(MergeBrands::class, ['keep_id' => $this->fuelStop->id, 'ids' => [$this->fuelSite7->id]])->assertNotRegistered();
        HisabiServer::tool(DeleteBrand::class, ['id' => $this->cornerShop->id])->assertNotRegistered();

        $this->assertEquals($before, $this->snapshot());
    }

    /**
     * @param  array<int, string>|null  $aliases
     */
    private function brand(string $name, ?Category $category, ?array $aliases, int $transactions): Brand
    {
        $brand = Brand::factory()->create(['name' => $name, 'category_id' => $category?->id, 'aliases' => $aliases]);

        Transaction::factory()->count($transactions)->create(['brand_id' => $brand->id, 'amount' => 25, 'created_at' => '2026-12-05 10:00:00', 'updated_at' => '2026-12-05 10:00:00']);

        return $brand->fresh();
    }

    /**
     * @param  array<int, Brand>  $others
     */
    private function askToMerge(Brand $keep, array $others): string
    {
        return $this->value(
            HisabiServer::tool(MergeBrands::class, ['keep_id' => $keep->id, 'ids' => array_map(fn (Brand $brand) => $brand->id, $others)])->assertOk(),
            'confirmation_id'
        );
    }

    private function askToDelete(Brand $brand): string
    {
        return $this->value(HisabiServer::tool(DeleteBrand::class, ['id' => $brand->id])->assertOk(), 'confirmation_id');
    }
}
