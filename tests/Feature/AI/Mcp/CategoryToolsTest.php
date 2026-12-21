<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\ConfirmDelete;
use App\Domains\AI\Mcp\Tools\CreateCategory;
use App\Domains\AI\Mcp\Tools\DeleteCategory;
use App\Domains\AI\Mcp\Tools\UndoChange;
use App\Domains\AI\Mcp\Tools\UpdateCategory;
use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Category\Models\Category;
use App\Domains\Goal\Models\Goal;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Tests\TestCase;

/**
 * Tidying categories from an AI app: creating one, renaming it or changing its type, color or icon, and deleting
 * it in two steps (its brands left without a category, its budgets no longer counting it), each logged as a
 * change named after the app and undone exactly.
 */
class CategoryToolsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Client $claude;
    private Category $groceries;
    private Category $dining;
    private Brand $cornerShop;
    private Brand $greenBakery;
    private Budget $food;
    private Budget $treats;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->claude = $this->connect('Claude');
        $this->groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES, 'color' => 'green', 'icon' => 'shopping-cart']);
        $this->dining = Category::factory()->create(['name' => 'Dining', 'type' => Category::EXPENSES, 'color' => 'orange', 'icon' => 'utensils']);
        Category::factory()->create(['name' => 'Salary', 'type' => Category::INCOME]);

        $this->cornerShop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $this->groceries->id]);
        $this->greenBakery = Brand::factory()->create(['name' => 'Green Bakery', 'category_id' => $this->groceries->id]);
        Brand::factory()->create(['name' => 'Noodle Bar', 'category_id' => $this->dining->id]);
        Transaction::factory()->count(2)->create(['brand_id' => $this->cornerShop->id, 'amount' => 40]);
        Transaction::factory()->create(['brand_id' => $this->greenBakery->id, 'amount' => 15]);

        // Food counts Groceries and Dining; Treats only Groceries
        $this->food = $this->budget('Food', [$this->groceries, $this->dining]);
        $this->treats = $this->budget('Treats', [$this->groceries]);

        // Every change below happens later than the rows were made, so undo is seen to put the old timestamps back
        $this->travel(5)->minutes();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // create_category

    public function test_it_creates_a_category_the_way_the_dialog_does(): void
    {
        $response = HisabiServer::tool(CreateCategory::class, ['name' => ' Pets ', 'type' => 'expenses', 'color' => 'purple', 'icon' => 'paw-print'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'category.name' => 'Pets',
                'category.type' => 'expenses',
                'category.color' => 'purple',
                'category.icon' => 'paw-print',
                'change.summary' => 'Created the category Pets',
            ]);

        $pets = Category::query()->where('name', 'Pets')->sole();
        $this->assertSame($this->value($response, 'category.id'), $pets->id);
        $this->assertSame([Category::EXPENSES, 'purple', 'paw-print'], [$pets->type, $pets->color, $pets->icon]);
        $this->assertSame('Created the category Pets', $this->lastChange()->description);
        $this->assertSame('Claude', $this->lastChange()->getProperty('app'));

        // The dialog's own color and icon when none are given
        HisabiServer::tool(CreateCategory::class, ['name' => 'Bonus', 'type' => 'income'])
            ->assertOk()
            ->assertStructuredContentPaths(['category.type' => 'income', 'category.color' => 'gray', 'category.icon' => 'wallet']);
    }

    public function test_create_category_refuses_what_the_dialog_would_refuse(): void
    {
        $before = $this->snapshot();

        foreach ([
            [['type' => 'expenses'], 'Give the category a name'],
            [['name' => '   ', 'type' => 'expenses'], 'Give the category a name'],
            [['name' => Str::repeat('A', 256), 'type' => 'expenses'], 'The name is too long'],
            [['name' => 'Pets'], 'The type is expenses, income, savings or investment.'],
            [['name' => 'Pets', 'type' => 'spending'], 'The type is expenses, income, savings or investment.'],
            [['name' => 'Pets', 'type' => 'expenses', 'color' => 'teal'], 'The color is one of red, blue, green, orange, purple, pink, indigo, gray.'],
            [['name' => 'Pets', 'type' => 'expenses', 'icon' => 'rocket'], 'The icon is one of the category dialog\'s'],
            [['name' => 'groceries', 'type' => 'expenses'], "There's already a category named Groceries (id {$this->groceries->id})."],
        ] as [$arguments, $error]) {
            HisabiServer::tool(CreateCategory::class, $arguments)->assertHasErrors([$error]);
        }

        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
    }

    public function test_undoing_a_created_category_removes_it(): void
    {
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(CreateCategory::class, ['name' => 'Pets', 'type' => 'expenses'])->assertOk(), 'change.group');
        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk()->assertStructuredContentPath('undone.summary', 'Created the category Pets');

        $this->assertEquals($before, $this->snapshot());
    }

    // update_category

    public function test_it_renames_a_category_and_changes_its_color_and_icon(): void
    {
        HisabiServer::tool(UpdateCategory::class, ['category' => 'groceries', 'name' => 'Supermarket'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'category' => ['id' => $this->groceries->id, 'name' => 'Supermarket', 'type' => 'expenses', 'color' => 'green', 'icon' => 'shopping-cart'],
                'changed' => true,
                'change.summary' => 'Renamed Groceries to Supermarket',
            ])
            ->assertStructuredContentMissingPath('note');

        HisabiServer::tool(UpdateCategory::class, ['id' => $this->groceries->id, 'color' => 'blue', 'icon' => 'storefront'])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Changed the color of Supermarket to blue; Changed the icon of Supermarket to storefront');

        $this->assertSame(['Supermarket', 'blue', 'storefront'], [$this->groceries->fresh()->name, $this->groceries->fresh()->color, $this->groceries->fresh()->icon]);
        $this->assertSame('Changed the color of Supermarket to blue; Changed the icon of Supermarket to storefront', $this->lastChange()->description);
    }

    public function test_changing_the_type_says_where_its_money_counts_now(): void
    {
        // No budget counts Gold: changing its type is never a budget's business
        $gold = Category::factory()->create(['name' => 'Gold', 'type' => Category::EXPENSES]);
        $goldsmith = Brand::factory()->create(['name' => 'Goldsmith', 'category_id' => $gold->id]);
        Transaction::factory()->count(2)->create(['brand_id' => $goldsmith->id, 'amount' => 1000]);

        HisabiServer::tool(UpdateCategory::class, ['id' => $gold->id, 'type' => 'investment'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'category.type' => 'investment',
                'note' => 'Its 2 transactions now count as investment, no longer as expenses.',
                'change.summary' => 'Changed Gold from expenses to investment',
            ]);

        $this->assertSame(Category::INVESTMENT, $gold->fresh()->type);
    }

    public function test_changing_the_type_is_refused_while_a_spending_budget_still_counts_it(): void
    {
        $before = $this->snapshot();

        HisabiServer::tool(UpdateCategory::class, ['id' => $this->groceries->id, 'type' => 'savings'])
            ->assertHasErrors([
                'Groceries is counted by the Food and Treats budgets, which count spending only; take it out of them with update_budget first, then change its type.',
            ]);

        $this->assertSame(Category::EXPENSES, $this->groceries->fresh()->type);
        $this->assertSame(95.0, $this->food->fresh()->total_transactions_amount);
        $this->assertSame(95.0, $this->treats->fresh()->total_transactions_amount);
        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
    }

    public function test_the_same_values_change_nothing(): void
    {
        HisabiServer::tool(UpdateCategory::class, ['id' => $this->groceries->id, 'name' => 'Groceries', 'type' => 'expenses', 'color' => 'green'])
            ->assertOk()
            ->assertStructuredContentPath('changed', false)
            ->assertStructuredContentMissingPath('change');

        $this->assertNull($this->lastChange());
    }

    public function test_update_category_refuses_what_the_dialog_would_refuse(): void
    {
        $before = $this->snapshot();

        foreach ([
            [['name' => 'Food'], 'Give the category\'s name, or its id from list_categories.'],
            [['id' => 999, 'name' => 'Food'], 'No category has id 999. list_categories gives the ids.'],
            [['category' => 'Pets', 'name' => 'Food'], 'No category matches "Pets".'],
            [['id' => $this->groceries->id], 'Give at least one of name, type, color or icon to change.'],
            [['id' => $this->groceries->id, 'name' => 'dining'], "There's already a category named Dining (id {$this->dining->id})."],
            [['id' => $this->groceries->id, 'type' => 'spending'], 'The type is expenses, income, savings or investment.'],
            [['id' => $this->groceries->id, 'color' => 'teal'], 'The color is one of'],
            [['id' => $this->groceries->id, 'icon' => 'rocket'], 'The icon is one of the category dialog\'s'],
            [['id' => $this->groceries->id, 'name' => Str::repeat('A', 256)], 'The name is too long'],
        ] as [$arguments, $error]) {
            HisabiServer::tool(UpdateCategory::class, $arguments)->assertHasErrors([$error]);
        }

        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
    }

    public function test_undoing_an_update_puts_back_exactly_what_was_there(): void
    {
        // Not counted by any budget, so its type is free to change
        $pets = Category::factory()->create(['name' => 'Pets', 'type' => Category::EXPENSES, 'color' => 'green', 'icon' => 'paw-print']);
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(UpdateCategory::class, [
            'id' => $pets->id, 'name' => 'Pet Supplies', 'type' => 'investment', 'color' => 'red', 'icon' => 'bank',
        ])->assertOk(), 'change.group');

        $this->assertSame(
            'Renamed Pets to Pet Supplies; Changed Pet Supplies from expenses to investment; Changed the color of Pet Supplies to red; Changed the icon of Pet Supplies to bank',
            $this->lastChange()->description
        );

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    // delete_category

    public function test_delete_category_changes_nothing_and_says_what_its_brands_and_budgets_are_left_with(): void
    {
        $before = $this->snapshot();

        $response = HisabiServer::tool(DeleteCategory::class, ['category' => 'Groceries'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'would_delete' => 'the category Groceries (expenses), with 2 brands and 3 transactions, counted by the Food and Treats budgets',
                'category' => ['id' => $this->groceries->id, 'name' => 'Groceries', 'type' => 'expenses', 'color' => 'green', 'icon' => 'shopping-cart', 'brands' => 2, 'transactions' => 3],
                'leaves' => 'Its 2 brands stay, with no category: Needs you lists them, and 3 transactions count in no total until each gets one.',
                'budgets' => [
                    ['id' => $this->food->id, 'name' => 'Food', 'counts_nothing_after' => false],
                    ['id' => $this->treats->id, 'name' => 'Treats', 'counts_nothing_after' => true],
                ],
            ]);

        $this->assertTrue(Str::isUuid($this->value($response, 'confirmation_id')));
        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
    }

    public function test_confirming_a_category_delete_leaves_its_brands_without_one_and_its_budgets_without_it(): void
    {
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($this->groceries)])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Deleted the category Groceries (2 brands now have no category)');

        $this->assertNull(Category::find($this->groceries->id));
        $this->assertNull($this->cornerShop->fresh()->category_id);
        $this->assertNull($this->greenBakery->fresh()->category_id);
        $this->assertSame(3, Transaction::count());
        $this->assertSame(2, Budget::count());
        $this->assertSame([$this->dining->id], DB::table('budget_category')->pluck('category_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame('Deleted the category Groceries (2 brands now have no category)', $this->lastChange()->description);
        $this->assertSame('Claude', $this->lastChange()->getProperty('app'));

        $salary = Category::query()->where('name', 'Salary')->sole();
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($salary)])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Deleted the category Salary');
    }

    public function test_undoing_a_category_delete_brings_back_the_category_its_brands_and_its_budget_rows(): void
    {
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($this->groceries)])->assertOk(), 'change.group');
        $this->assertNotEquals($before, $this->snapshot());

        HisabiServer::tool(UndoChange::class, ['group' => $group])
            ->assertOk()
            ->assertStructuredContentPath('undone.summary', 'Deleted the category Groceries (2 brands now have no category)');

        // The category with its id, both brands back in it, and the budget_category rows with their ids and timestamps
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_deleting_a_category_names_the_goals_counting_it_and_undo_puts_them_back(): void
    {
        $goal = Goal::factory()->create(['name' => 'Rainy day', 'starts_on' => '2026-12-01', 'due_on' => '2027-03-31']);
        DB::table('goal_category')->insert([
            'goal_id' => $goal->id, 'category_id' => $this->groceries->id, 'created_at' => '2026-12-01 08:00:00', 'updated_at' => '2026-12-01 08:00:00',
        ]);
        $before = $this->snapshot();

        HisabiServer::tool(DeleteCategory::class, ['id' => $this->groceries->id])
            ->assertOk()
            ->assertStructuredContentPath('would_delete', 'the category Groceries (expenses), with 2 brands and 3 transactions, counted by the Food and Treats budgets and the Rainy day goal');

        $group = $this->value(HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($this->groceries)])->assertOk(), 'change.group');
        $this->assertSame(0, DB::table('goal_category')->count());
        $this->assertTrue(Goal::whereKey($goal->id)->exists());

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        // The goal counts Groceries again, with the same goal_category row
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_undoing_a_category_delete_refuses_once_one_of_its_brands_has_another_category(): void
    {
        $group = $this->value(HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($this->groceries)])->assertOk(), 'change.group');

        // The owner sorts it in Needs you
        $this->cornerShop->update(['category_id' => $this->dining->id]);

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertHasErrors(["Brand {$this->cornerShop->id} has been changed since."]);
        $this->assertNull(Category::find($this->groceries->id));
    }

    public function test_confirming_a_category_delete_refuses_one_that_changed_since(): void
    {
        $confirmation = $this->askToDelete($this->groceries);
        Brand::factory()->create(['name' => 'Fruit Stand', 'category_id' => $this->groceries->id]);

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertHasErrors(["That category has changed since: it's now the category Groceries (expenses), with 3 brands and 3 transactions"]);
        $this->assertNotNull($this->groceries->fresh());
        $this->assertNull($this->lastChange());
    }

    public function test_a_category_confirmation_never_deletes_a_brand_with_the_same_id(): void
    {
        $pets = Category::factory()->create(['id' => 900, 'name' => 'Pets', 'type' => Category::EXPENSES]);
        $petCorner = Brand::factory()->create(['id' => 900, 'name' => 'Pet Corner', 'category_id' => $this->dining->id]);

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($pets)])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Deleted the category Pets');

        $this->assertNull(Category::find(900));
        $this->assertSame($this->dining->id, (int) $petCorner->fresh()->category_id);
    }

    public function test_a_connection_that_may_only_see_has_no_category_tools(): void
    {
        $this->actAs($this->claude, ['mcp:read']);
        $before = $this->snapshot();

        HisabiServer::tool(CreateCategory::class, ['name' => 'Pets', 'type' => 'expenses'])->assertNotRegistered();
        HisabiServer::tool(UpdateCategory::class, ['id' => $this->groceries->id, 'name' => 'Food'])->assertNotRegistered();
        HisabiServer::tool(DeleteCategory::class, ['id' => $this->groceries->id])->assertNotRegistered();

        $this->assertEquals($before, $this->snapshot());
    }

    private function askToDelete(Category $category): string
    {
        return $this->value(HisabiServer::tool(DeleteCategory::class, ['id' => $category->id])->assertOk(), 'confirmation_id');
    }

    /**
     * A monthly budget, its budget_category rows written with timestamps, so undo is seen to bring back exactly the rows there were.
     *
     * @param  array<int, Category>  $categories
     */
    private function budget(string $name, array $categories): Budget
    {
        $budget = Budget::factory()->create([
            'name' => $name, 'amount' => 500, 'reoccurrence' => Budget::MONTHLY, 'period' => 1, 'saving' => false,
            'start_at' => '2026-12-01 00:00:00', 'end_at' => null,
        ]);

        foreach ($categories as $category) {
            DB::table('budget_category')->insert([
                'budget_id' => $budget->id,
                'category_id' => $category->id,
                'created_at' => '2026-12-01 08:00:00',
                'updated_at' => '2026-12-01 08:00:00',
            ]);
        }

        return $budget;
    }
}
