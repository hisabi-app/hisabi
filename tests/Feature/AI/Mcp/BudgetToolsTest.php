<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\ConfirmDelete;
use App\Domains\AI\Mcp\Tools\CreateBudget;
use App\Domains\AI\Mcp\Tools\DeleteBudget;
use App\Domains\AI\Mcp\Tools\UndoChange;
use App\Domains\AI\Mcp\Tools\UpdateBudget;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Tests\TestCase;

/**
 * Planning from an AI app: creating, changing and deleting budgets (deletes in two steps), with the rules
 * the app's budget form follows, each logged as a change named after the app, and undone exactly.
 */
class BudgetToolsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Client $claude;
    private Category $groceries;
    private Category $dining;
    private Category $transport;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->claude = $this->connect('Claude');
        $this->groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $this->dining = Category::factory()->create(['name' => 'Dining', 'type' => Category::EXPENSES]);
        $this->transport = Category::factory()->create(['name' => 'Transport', 'type' => Category::EXPENSES]);
        Category::factory()->create(['name' => 'Salary', 'type' => Category::INCOME]);
        Category::factory()->create(['name' => 'Rainy Day', 'type' => Category::SAVINGS]);

        $cornerShop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $this->groceries->id]);
        $noodleBar = Brand::factory()->create(['name' => 'Noodle Bar', 'category_id' => $this->dining->id]);
        Transaction::factory()->create(['brand_id' => $cornerShop->id, 'amount' => 300, 'created_at' => '2026-12-05 10:00:00']);
        Transaction::factory()->create(['brand_id' => $noodleBar->id, 'amount' => 120, 'created_at' => '2026-12-10 20:00:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_creates_a_monthly_budget_the_way_the_app_does(): void
    {
        $response = HisabiServer::tool(CreateBudget::class, [
            'name' => ' Groceries ',
            'amount' => 1500,
            'period' => 'monthly',
            'start' => '2026-12-01',
            'categories' => ['groceries', 'Dining'],
        ])
            ->assertOk()
            ->assertStructuredContentPaths([
                'budget.name' => 'Groceries',
                'budget.period' => 'monthly',
                'budget.limit' => 1500,
                'budget.spent' => 420,
                'budget.remaining' => 1080,
                'budget.status' => 'On track',
                'budget.from' => '2026-12-01',
                'budget.to' => '2026-12-31',
                'budget.categories' => ['Dining', 'Groceries'],
                'change.summary' => 'Created the Groceries budget, 1,500.00 a month',
                'currency' => 'AED',
            ]);

        $budget = Budget::sole();
        $this->assertSame($this->value($response, 'budget.id'), $budget->id);
        $this->assertSame(
            ['name' => 'Groceries', 'amount' => 1500.0, 'reoccurrence' => Budget::MONTHLY, 'period' => 1, 'saving' => false, 'start_at' => '2026-12-01 00:00:00', 'end_at' => null],
            [
                'name' => $budget->name, 'amount' => $budget->amount, 'reoccurrence' => $budget->reoccurrence, 'period' => (int) $budget->period,
                'saving' => (bool) $budget->saving, 'start_at' => $budget->start_at->format('Y-m-d H:i:s'), 'end_at' => $budget->end_at,
            ]
        );
        $this->assertEqualsCanonicalizing([$this->groceries->id, $this->dining->id], $budget->categories->modelKeys());

        $change = $this->lastChange();
        $this->assertSame('Created the Groceries budget, 1,500.00 a month', $change->description);
        $this->assertSame('Claude', $change->getProperty('app'));
        $this->assertSame($this->value($response, 'change.group'), $change->getProperty('group'));
    }

    public function test_it_creates_weekly_and_custom_budgets(): void
    {
        HisabiServer::tool(CreateBudget::class, ['name' => 'Coffee', 'amount' => 50.5, 'period' => 'weekly', 'start' => '2026-12-14', 'categories' => ['Dining']])
            ->assertOk()
            ->assertStructuredContentPaths(['budget.period' => 'weekly', 'budget.from' => '2026-12-14', 'budget.to' => '2026-12-20', 'change.summary' => 'Created the Coffee budget, 50.50 a week']);

        // A custom budget's last day counts in full: it's stored as the first day after it, as the app stores it
        HisabiServer::tool(CreateBudget::class, ['name' => 'Trip', 'amount' => 3000, 'period' => 'custom', 'start' => '2027-01-02', 'end' => '2027-01-16', 'categories' => ['Transport', 'Dining']])
            ->assertOk()
            ->assertStructuredContentPaths([
                'budget.period' => 'custom',
                'budget.from' => '2027-01-02',
                'budget.to' => '2027-01-16',
                'budget.spent' => 0,
                'change.summary' => 'Created the Trip budget, 3,000.00 from 2 Jan 2027 to 16 Jan 2027',
            ]);

        $trip = Budget::query()->where('name', 'Trip')->sole();
        $this->assertSame(Budget::CUSTOM, $trip->reoccurrence);
        $this->assertSame('2027-01-02 00:00:00', $trip->start_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-17 00:00:00', $trip->end_at->format('Y-m-d H:i:s'));
        $this->assertSame('Created the Trip budget, 3,000.00 from 2 Jan 2027 to 16 Jan 2027', $this->lastChange()->description);
    }

    public function test_create_budget_refuses_what_the_app_would_refuse(): void
    {
        $valid = ['name' => 'Groceries', 'amount' => 1500, 'period' => 'monthly', 'start' => '2026-12-01', 'categories' => ['Groceries']];

        foreach ([
            [['name' => null], 'Give the budget a name'],
            [['name' => '   '], 'Give the budget a name'],
            [['name' => Str::repeat('A', 256)], 'The name is too long'],
            [['amount' => null], 'Give the amount'],
            [['amount' => 0], 'The amount is a positive number'],
            [['amount' => -20], 'The amount is a positive number'],
            [['amount' => 'lots'], 'The amount is a positive number'],
            [['amount' => 1500.555], 'The amount has at most two decimals'],
            [['amount' => 1000000], 'The amount is too large'],
            [['period' => null], 'The period is monthly, weekly, yearly or custom.'],
            [['period' => 'fortnightly'], 'The period is monthly, weekly, yearly or custom.'],
            // The start the app's form fills in from the owner's own calendar: required, never the server's day
            [['start' => null], 'Give the first day, start'],
            [['start' => '2026/12/01'], 'Dates must be YYYY-MM-DD'],
            [['start' => '2026-02-30'], 'Dates must be YYYY-MM-DD'],
            [['period' => 'custom'], 'A custom budget needs its last day, end'],
            [['period' => 'custom', 'end' => '2026-11-30'], 'The last day, end, can\'t be before the first, start.'],
            [['end' => '2026-12-31'], 'Only a custom budget has an end'],
            [['categories' => null], 'Give the categories it counts'],
            [['categories' => []], 'Give the categories it counts'],
            [['categories' => 'Groceries'], 'Give the categories it counts'],
            [['categories' => ['Groceries', 'groceries']], 'Groceries is given twice'],
            [['categories' => ['Salary']], 'Salary is an income category. A budget counts spending'],
            [['categories' => ['Rainy Day']], 'Rainy Day is a savings category'],
        ] as [$change, $error]) {
            HisabiServer::tool(CreateBudget::class, array_filter([...$valid, ...$change], fn ($value) => $value !== null))->assertHasErrors([$error]);
        }

        $this->assertSame(0, Budget::count());
        $this->assertSame(0, DB::table('budget_category')->count());
        $this->assertNull($this->lastChange());
    }

    public function test_create_budget_refuses_a_monthly_or_yearly_start_that_would_drift(): void
    {
        $valid = ['name' => 'Groceries', 'amount' => 1500, 'categories' => ['Groceries']];

        HisabiServer::tool(CreateBudget::class, [...$valid, 'period' => 'monthly', 'start' => '2026-01-31'])
            ->assertHasErrors(['A monthly budget repeats from a day between the 1st and the 28th; Hisabi\'s form uses the 1st.']);
        HisabiServer::tool(CreateBudget::class, [...$valid, 'period' => 'yearly', 'start' => '2028-02-29'])
            ->assertHasErrors(['A yearly budget can\'t repeat from 29 February; Hisabi\'s form uses 1 January.']);

        $this->assertSame(0, Budget::count());
        $this->assertNull($this->lastChange());

        // The latest day that doesn't drift: its window this year reads from the 28th of last month to the 27th of this one
        HisabiServer::tool(CreateBudget::class, [...$valid, 'period' => 'monthly', 'start' => '2026-01-28'])
            ->assertOk()
            ->assertStructuredContentPaths(['budget.from' => '2026-11-28', 'budget.to' => '2026-12-27']);
    }

    public function test_an_unknown_category_comes_back_with_the_closest_names(): void
    {
        $valid = ['name' => 'Food', 'amount' => 500, 'period' => 'monthly', 'start' => '2026-12-01'];

        HisabiServer::tool(CreateBudget::class, [...$valid, 'categories' => ['Groceries', 'Dinner']])
            ->assertHasErrors(['No category matches "Dinner". The closest: ', 'Dining']);

        $budget = $this->budget('Food', 500, [$this->groceries]);

        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'categories' => ['Dinner']])
            ->assertHasErrors(['No category matches "Dinner". The closest: ', 'Dining']);

        $this->assertSame(1, Budget::count());
        $this->assertSame([$this->groceries->id], $budget->categories()->pluck('categories.id')->all());
        $this->assertNull($this->lastChange());
    }

    public function test_undoing_a_created_budget_removes_it_and_its_categories_rows(): void
    {
        $before = $this->snapshot();

        $group = $this->value(
            HisabiServer::tool(CreateBudget::class, ['name' => 'Food', 'amount' => 900, 'period' => 'monthly', 'start' => '2026-12-01', 'categories' => ['Groceries', 'Dining']])->assertOk(),
            'change.group'
        );

        $this->assertSame(1, Budget::count());
        $this->assertSame(2, DB::table('budget_category')->count());

        HisabiServer::tool(UndoChange::class, ['group' => $group])
            ->assertOk()
            ->assertStructuredContentPaths(['undone.summary' => 'Created the Food budget, 900.00 a month', 'undone.app' => 'Claude']);

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_changing_the_amount_of_a_budget_named_in_plain_words(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries]);

        HisabiServer::tool(UpdateBudget::class, ['budget' => 'groceries', 'amount' => 1800])
            ->assertOk()
            ->assertStructuredContentPaths([
                'budget.id' => $budget->id,
                'budget.limit' => 1800,
                'budget.spent' => 300,
                'changed' => true,
                'change.summary' => 'Changed the Groceries budget to 1,800.00 a month',
                'currency' => 'AED',
            ]);

        $this->assertEquals(1800, $budget->fresh()->amount);
        $this->assertSame('Changed the Groceries budget to 1,800.00 a month', $this->lastChange()->description);
        $this->assertSame('Claude', $this->lastChange()->getProperty('app'));
    }

    public function test_replacing_a_budgets_categories(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries, $this->dining]);

        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'categories' => ['Groceries', 'Transport']])
            ->assertOk()
            ->assertStructuredContentPaths(['budget.categories' => ['Groceries', 'Transport'], 'budget.spent' => 300, 'change.summary' => 'Changed the Groceries budget\'s categories']);

        $this->assertEqualsCanonicalizing([$this->groceries->id, $this->transport->id], $budget->categories()->pluck('categories.id')->all());
        // Groceries' row stays as it was: only the rows that went and came are written
        $this->assertSame(1, DB::table('budget_category')->where('category_id', $this->groceries->id)->whereNotNull('created_at')->count());
    }

    public function test_renaming_a_budget_and_changing_several_things_at_once(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries]);

        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'name' => 'Food'])
            ->assertOk()
            ->assertStructuredContentPaths(['budget.name' => 'Food', 'change.summary' => 'Renamed the Groceries budget to Food']);

        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'name' => 'Food and drink', 'categories' => ['Groceries', 'Dining']])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Renamed the Food budget to Food and drink, and changed its categories');

        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'amount' => 2000, 'name' => 'Eating', 'categories' => ['Dining']])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Changed the Food and drink budget to 2,000.00 a month, and renamed it Eating and changed its categories');
    }

    public function test_a_new_period_needs_its_start_day(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries]);

        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'period' => 'weekly'])
            ->assertHasErrors(['Give start with the new period: the first day it repeats from']);

        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'period' => 'weekly', 'start' => '2026-12-14'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'budget.period' => 'weekly',
                'budget.from' => '2026-12-14',
                'budget.to' => '2026-12-20',
                'change.summary' => 'Changed the Groceries budget to 1,500.00 a week from 14 Dec',
            ]);

        $budget->refresh();
        $this->assertSame(Budget::WEEKLY, $budget->reoccurrence);
        $this->assertSame('2026-12-14 00:00:00', $budget->start_at->format('Y-m-d H:i:s'));
        $this->assertNull($budget->end_at);
    }

    public function test_a_budget_made_custom_needs_its_days_and_one_made_monthly_loses_its_end(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries]);

        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'period' => 'custom', 'start' => '2026-12-01'])
            ->assertHasErrors(['A custom budget needs its last day, end']);
        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'period' => 'custom', 'start' => '2026-12-01', 'end' => '2026-11-30'])
            ->assertHasErrors(['The last day, end (2026-11-30), can\'t be before the first, start (2026-12-01).']);

        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'period' => 'custom', 'start' => '2026-12-01', 'end' => '2026-12-24'])
            ->assertOk()
            ->assertStructuredContentPaths(['budget.to' => '2026-12-24', 'change.summary' => 'Changed the Groceries budget to 1,500.00 from 1 Dec to 24 Dec']);
        $this->assertSame('2026-12-25 00:00:00', $budget->fresh()->end_at->format('Y-m-d H:i:s'));

        // A custom budget's last day alone, checked against the first day it has
        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'end' => '2026-11-15'])
            ->assertHasErrors(['The last day, end (2026-11-15), can\'t be before the first, start (2026-12-01).']);
        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'end' => '2026-12-31'])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Changed the Groceries budget to 1,500.00 from 1 Dec to 31 Dec');

        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'period' => 'monthly', 'start' => '2027-01-01'])
            ->assertOk()
            ->assertStructuredContentPath('change.summary', 'Changed the Groceries budget to 1,500.00 a month from 1 Jan 2027');

        $budget->refresh();
        $this->assertSame(Budget::MONTHLY, $budget->reoccurrence);
        $this->assertNull($budget->end_at);
    }

    public function test_the_same_values_change_nothing(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries]);

        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'amount' => 1500, 'name' => 'Groceries', 'categories' => ['Groceries']])
            ->assertOk()
            ->assertStructuredContentPaths(['changed' => false, 'budget.limit' => 1500])
            ->assertStructuredContentMissingPath('change');

        $this->assertNull($this->lastChange());
    }

    public function test_update_budget_refuses_what_the_app_would_refuse(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries]);
        $before = $this->snapshot();

        foreach ([
            [[], 'Give the budget\'s name, or its id from budgets.'],
            [['amount' => 1800], 'Give the budget\'s name, or its id from budgets.'],
            [['id' => 999, 'amount' => 1800], 'No budget has id 999. budgets gives the ids.'],
            [['id' => 'one', 'amount' => 1800], 'The id is a whole number'],
            [['budget' => 'Holiday', 'amount' => 1800], 'No budget matches "Holiday". The closest: Groceries.'],
            [['id' => $budget->id], 'Give at least one of name, amount, period, start, end or categories to change.'],
            [['id' => $budget->id, 'amount' => 0], 'The amount is a positive number'],
            [['id' => $budget->id, 'amount' => -10], 'The amount is a positive number'],
            [['id' => $budget->id, 'amount' => 12.345], 'The amount has at most two decimals'],
            [['id' => $budget->id, 'name' => Str::repeat('A', 256)], 'The name is too long'],
            [['id' => $budget->id, 'period' => 'daily', 'start' => '2026-12-20'], 'The period is monthly, weekly, yearly or custom.'],
            [['id' => $budget->id, 'start' => '1 Dec 2026'], 'Dates must be YYYY-MM-DD'],
            [['id' => $budget->id, 'end' => '2026-12-31'], 'Only a custom budget has an end; a monthly budget starts again every period'],
            [['id' => $budget->id, 'categories' => []], 'A budget counts at least one category.'],
            [['id' => $budget->id, 'categories' => ['Salary']], 'Salary is an income category'],
            [['id' => $budget->id, 'categories' => ['Dining', 'dining']], 'Dining is given twice'],
        ] as [$arguments, $error]) {
            HisabiServer::tool(UpdateBudget::class, $arguments)->assertHasErrors([$error]);
        }

        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
    }

    public function test_update_budget_refuses_a_monthly_or_yearly_start_that_would_drift(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries]);

        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'period' => 'monthly', 'start' => '2026-01-31'])
            ->assertHasErrors(['A monthly budget repeats from a day between the 1st and the 28th; Hisabi\'s form uses the 1st.']);
        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'period' => 'yearly', 'start' => '2028-02-29'])
            ->assertHasErrors(['A yearly budget can\'t repeat from 29 February; Hisabi\'s form uses 1 January.']);

        // Already monthly, from before this check existed: re-asserting the period without a new start still drifts
        $bad = $this->budget('Old', 500, [$this->transport], ['start_at' => '2026-01-31 00:00:00']);
        HisabiServer::tool(UpdateBudget::class, ['id' => $bad->id, 'period' => 'monthly'])
            ->assertHasErrors(['A monthly budget repeats from a day between the 1st and the 28th; Hisabi\'s form uses the 1st.']);

        $this->assertEquals(1500, $budget->fresh()->amount);
        $this->assertSame('2026-01-31 00:00:00', $bad->fresh()->start_at->format('Y-m-d H:i:s'));
        $this->assertNull($this->lastChange());
    }

    public function test_a_name_several_budgets_share_needs_the_id(): void
    {
        $first = $this->budget('Groceries', 1500, [$this->groceries]);
        $second = $this->budget('Groceries', 200, [$this->dining]);

        HisabiServer::tool(UpdateBudget::class, ['budget' => 'Groceries', 'amount' => 1800])
            ->assertHasErrors(["2 budgets are named Groceries (ids {$first->id} and {$second->id}); give the id."]);
        HisabiServer::tool(DeleteBudget::class, ['budget' => 'groceries'])
            ->assertHasErrors(['2 budgets are named Groceries']);

        HisabiServer::tool(UpdateBudget::class, ['id' => $second->id, 'amount' => 250])->assertOk();
        $this->assertEquals(1500, $first->fresh()->amount);
        $this->assertEquals(250, $second->fresh()->amount);
    }

    public function test_undoing_an_update_puts_back_the_fields_and_the_categories(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries, $this->dining]);
        $before = $this->snapshot();
        $this->travel(5)->minutes();

        $group = $this->value(HisabiServer::tool(UpdateBudget::class, [
            'id' => $budget->id,
            'name' => 'Weekly shop',
            'amount' => 400,
            'period' => 'weekly',
            'start' => '2026-12-14',
            'categories' => ['Groceries', 'Transport'],
        ])->assertOk(), 'change.group');

        $this->assertSame('Weekly shop', $budget->fresh()->name);
        $this->assertNotEquals($before, $this->snapshot());

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_undoing_an_update_that_made_a_custom_budget_monthly_puts_its_end_back(): void
    {
        $budget = $this->budget('Trip', 3000, [$this->transport], ['reoccurrence' => Budget::CUSTOM, 'start_at' => '2026-12-01 00:00:00', 'end_at' => '2026-12-25 00:00:00']);
        $before = $this->snapshot();
        $this->travel(5)->minutes();

        $group = $this->value(HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'period' => 'monthly', 'start' => '2027-01-01'])->assertOk(), 'change.group');
        $this->assertNull($budget->fresh()->end_at);

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_delete_budget_changes_nothing_and_gives_a_confirmation_id(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries, $this->dining]);

        $response = HisabiServer::tool(DeleteBudget::class, ['budget' => 'Groceries'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'would_delete' => 'the Groceries budget, 1,500.00 a month, counting Dining and Groceries',
                'budget.id' => $budget->id,
                'budget.status' => 'On track',
                'keeps' => 'Its categories and their transactions stay as they are; only the budget goes.',
                'expires_at' => now()->addMinutes(10)->toIso8601String(),
            ])
            ->assertStructuredContentPath('next', fn (string $next) => str_contains($next, 'Ask the person'));

        $this->assertTrue(Str::isUuid($this->value($response, 'confirmation_id')));
        $this->assertNotNull($budget->fresh());
        $this->assertSame(2, DB::table('budget_category')->count());
        $this->assertNull($this->lastChange());
    }

    public function test_delete_budget_refuses_an_unknown_budget(): void
    {
        $this->budget('Groceries', 1500, [$this->groceries]);

        HisabiServer::tool(DeleteBudget::class, ['id' => 999])->assertHasErrors(['No budget has id 999.']);
        HisabiServer::tool(DeleteBudget::class, ['budget' => 'Holiday'])->assertHasErrors(['No budget matches "Holiday". The closest: Groceries.']);
        HisabiServer::tool(DeleteBudget::class, [])->assertHasErrors(['Give the budget\'s name, or its id from budgets.']);
    }

    public function test_confirm_delete_deletes_a_budget_once_and_leaves_its_categories_and_transactions(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries, $this->dining]);
        $confirmation = $this->askToDelete($budget);

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertOk()
            ->assertStructuredContentPaths([
                'deleted' => 'the Groceries budget, 1,500.00 a month, counting Dining and Groceries',
                'change.summary' => 'Deleted the Groceries budget',
            ]);

        $this->assertNull($budget->fresh());
        $this->assertSame(0, DB::table('budget_category')->count());
        $this->assertSame(5, Category::count());
        $this->assertSame(2, Transaction::count());
        $this->assertSame('Deleted the Groceries budget', $this->lastChange()->description);
        $this->assertSame('Claude', $this->lastChange()->getProperty('app'));

        // Used once
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertHasErrors(['That confirmation id is unknown, has expired (ids last 10 minutes), or was used already.']);
        $this->assertCount(1, app(ChangeLog::class)->latest());
    }

    public function test_undoing_a_confirmed_budget_delete_brings_it_back_with_its_categories_rows(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries, $this->dining]);
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($budget)])->assertOk(), 'change.group');
        $this->assertSame(0, Budget::count());

        HisabiServer::tool(UndoChange::class, ['group' => $group])
            ->assertOk()
            ->assertStructuredContentPath('undone.summary', 'Deleted the Groceries budget');

        // The budget and its budget_category rows, with their ids and timestamps
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_confirm_delete_refuses_another_apps_confirmation_id_for_a_budget(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries]);
        $confirmation = $this->askToDelete($budget);

        $this->connect('ChatGPT');
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])->assertHasErrors(['That confirmation id is unknown']);
        $this->assertNotNull($budget->fresh());

        // Trying it didn't use it up for the app that asked
        $this->actAs($this->claude);
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])->assertOk();
        $this->assertNull($budget->fresh());
    }

    public function test_confirm_delete_refuses_an_expired_confirmation_id_for_a_budget(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries]);
        $confirmation = $this->askToDelete($budget);

        $this->travel(11)->minutes();

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])->assertHasErrors(['has expired']);
        $this->assertNotNull($budget->fresh());
        $this->assertNull($this->lastChange());
    }

    public function test_confirm_delete_refuses_a_budget_that_changed_or_went_since_it_was_described(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries]);
        $confirmation = $this->askToDelete($budget);

        // Changed in the app before the person agreed
        $budget->update(['amount' => 1600]);

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertHasErrors(["That budget has changed since: it's now the Groceries budget, 1,600.00 a month, counting Groceries."]);
        $this->assertNotNull($budget->fresh());

        $confirmation = $this->askToDelete($budget);
        $budget->categories()->detach();
        $budget->delete();

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])->assertHasErrors(['That budget has been deleted already.']);
        $this->assertNull($this->lastChange());
    }

    public function test_a_connection_that_may_only_see_has_no_plan_tools(): void
    {
        $budget = $this->budget('Groceries', 1500, [$this->groceries]);
        $this->actAs($this->claude, ['mcp:read']);

        HisabiServer::tool(CreateBudget::class, ['name' => 'Food', 'amount' => 500, 'period' => 'monthly', 'start' => '2026-12-01', 'categories' => ['Dining']])->assertNotRegistered();
        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'amount' => 1800])->assertNotRegistered();
        HisabiServer::tool(DeleteBudget::class, ['id' => $budget->id])->assertNotRegistered();

        $this->assertSame(1, Budget::count());
        $this->assertEquals(1500, $budget->fresh()->amount);
    }

    private function askToDelete(Budget $budget): string
    {
        return $this->value(HisabiServer::tool(DeleteBudget::class, ['id' => $budget->id])->assertOk(), 'confirmation_id');
    }

    /**
     * A monthly budget from 1 December (unless $attributes say otherwise), its budget_category rows written
     * with timestamps, so undo is seen to bring back exactly the rows there were.
     *
     * @param  array<int, Category>  $categories
     */
    private function budget(string $name, float $amount, array $categories, array $attributes = []): Budget
    {
        $budget = Budget::factory()->create([
            'name' => $name,
            'amount' => $amount,
            'reoccurrence' => Budget::MONTHLY,
            'period' => 1,
            'saving' => false,
            'start_at' => '2026-12-01 00:00:00',
            'end_at' => null,
            'created_at' => '2026-12-01 08:00:00',
            'updated_at' => '2026-12-01 08:00:00',
            ...$attributes,
        ]);

        foreach ($categories as $category) {
            DB::table('budget_category')->insert([
                'budget_id' => $budget->id,
                'category_id' => $category->id,
                'created_at' => '2026-12-01 08:00:00',
                'updated_at' => '2026-12-01 08:00:00',
            ]);
        }

        return $budget->fresh();
    }
}
