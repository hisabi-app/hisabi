<?php

namespace Tests\Feature\AI;

use App\Domains\AI\Exceptions\CannotUndoChange;
use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\UpdateBudget;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\AI\Mcp\ActsAsAnAiApp;
use Tests\TestCase;

class ChangeLogTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private ChangeLog $changes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->changes = new ChangeLog;
    }

    private function lastGroup(): string
    {
        return $this->changes->latest(1)->first()->getProperty('group');
    }

    private function addTransaction(Brand $brand, array $attributes = []): Transaction
    {
        return $this->changes->run('Added a transaction', 'Claude', function (ChangeRecorder $change) use ($brand, $attributes) {
            $transaction = Transaction::factory()->create(['brand_id' => $brand->id] + $attributes);
            $change->created($transaction);

            return $transaction;
        });
    }

    public function test_a_change_is_listed_with_its_summary_and_the_app_that_made_it(): void
    {
        $brand = Brand::factory()->create();

        $this->changes->run('Added 45.00 at Corner Shop', 'ChatGPT', fn (ChangeRecorder $change) => $change->created(
            Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 45])
        ));

        $latest = $this->changes->latest();

        $this->assertCount(1, $latest);
        $this->assertSame('Added 45.00 at Corner Shop', $latest[0]->description);
        $this->assertSame('ChatGPT', $latest[0]->getProperty('app'));
        $this->assertNull($latest[0]->getProperty('undone_at'));
    }

    public function test_a_change_that_wrote_nothing_is_not_listed(): void
    {
        $this->changes->run('Looked around', 'Claude', fn () => null);

        $this->assertCount(0, $this->changes->latest());
    }

    public function test_a_write_that_fails_leaves_nothing_behind(): void
    {
        $brand = Brand::factory()->create();

        try {
            $this->changes->run('Added two transactions', 'Claude', function (ChangeRecorder $change) use ($brand) {
                $change->created(Transaction::factory()->create(['brand_id' => $brand->id]));

                throw new RuntimeException('The second one failed');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, Transaction::count());
        $this->assertCount(0, $this->changes->latest());
    }

    public function test_undo_removes_a_transaction_it_added(): void
    {
        $transaction = $this->addTransaction(Brand::factory()->create(), ['amount' => 45.5]);

        $undone = $this->changes->undo($this->lastGroup());

        $this->assertNull(Transaction::find($transaction->id));
        $this->assertNotNull($undone->getProperty('undone_at'));
    }

    public function test_a_change_cannot_be_undone_twice(): void
    {
        $this->addTransaction(Brand::factory()->create());
        $this->changes->undo($group = $this->lastGroup());

        $this->expectException(CannotUndoChange::class);
        $this->expectExceptionMessage('already been undone');

        $this->changes->undo($group);
    }

    public function test_undo_puts_back_what_an_update_changed(): void
    {
        $transaction = Transaction::factory()->create(['amount' => 45, 'note' => 'Lunch']);

        $this->changes->run('Changed a transaction', 'Claude', function (ChangeRecorder $change) use ($transaction) {
            $before = $transaction->getAttributes();
            $transaction->update(['amount' => 54, 'note' => 'Dinner']);
            $change->updated($transaction->fresh(), $before);
        });

        $this->changes->undo($this->lastGroup());

        $transaction->refresh();
        $this->assertEquals(45, $transaction->amount);
        $this->assertSame('Lunch', $transaction->note);
    }

    public function test_undo_puts_back_a_column_the_row_was_made_without(): void
    {
        // Made without a note, so the model's attributes from before the write hold no note at all
        $transaction = Transaction::query()->create(['amount' => 45, 'brand_id' => Brand::factory()->create()->id, 'created_at' => '2026-12-03']);
        $this->assertArrayNotHasKey('note', $transaction->getAttributes());
        // Later, so updated_at changes too and undo has something to write back even without the note
        $this->travel(1)->minutes();

        $this->changes->run('Changed the note', 'Claude', function (ChangeRecorder $change) use ($transaction) {
            $before = $transaction->getAttributes();
            $transaction->update(['note' => 'Dinner']);
            $change->updated($transaction->fresh(), $before);
        });

        $this->changes->undo($this->lastGroup());

        $this->assertNull($transaction->fresh()->note);
    }

    public function test_undo_changes_nothing_when_a_row_has_changed_since(): void
    {
        $transaction = Transaction::factory()->create(['amount' => 45]);

        $brand = $this->changes->run('Changed an amount and added a brand', 'Claude', function (ChangeRecorder $change) use ($transaction) {
            $before = $transaction->getAttributes();
            $transaction->update(['amount' => 54]);
            $change->updated($transaction->fresh(), $before);

            $brand = Brand::factory()->create(['name' => 'Corner Shop']);
            $change->created($brand);

            return $brand;
        });

        // Edited in the app afterwards
        $transaction->update(['amount' => 60]);

        try {
            $this->changes->undo($this->lastGroup());
            $this->fail('Undo should have refused');
        } catch (CannotUndoChange $e) {
            $this->assertStringContainsString('changed since', $e->getMessage());
        }

        $this->assertEquals(60, $transaction->fresh()->amount);
        $this->assertNotNull(Brand::find($brand->id));
        $this->assertNull($this->changes->latest(1)->first()->getProperty('undone_at'));
    }

    public function test_undo_brings_a_deleted_row_back_with_its_id(): void
    {
        $category = Category::factory()->create(['name' => 'Snacks']);

        $this->changes->run('Deleted Snacks', 'Claude', function (ChangeRecorder $change) use ($category) {
            $change->deleted($category);
            DB::table('categories')->where('id', $category->id)->delete();
        });

        $this->changes->undo($this->lastGroup());

        $this->assertSame('Snacks', Category::find($category->id)?->name);
    }

    public function test_undo_moves_transactions_back_to_the_brands_they_came_from(): void
    {
        [$first, $second, $kept] = Brand::factory()->count(3)->create();
        $a = Transaction::factory()->create(['brand_id' => $first->id]);
        $b = Transaction::factory()->create(['brand_id' => $second->id]);

        $this->changes->run('Merged two brands', 'Claude', function (ChangeRecorder $change) use ($a, $b, $first, $second, $kept) {
            Transaction::whereIn('id', [$a->id, $b->id])->update(['brand_id' => $kept->id]);
            $change->columnChanged(Transaction::class, 'brand_id', [$a->id => $first->id, $b->id => $second->id], $kept->id);
        });

        $this->changes->undo($this->lastGroup());

        $this->assertSame($first->id, (int) $a->fresh()->brand_id);
        $this->assertSame($second->id, (int) $b->fresh()->brand_id);
    }

    public function test_undo_refuses_to_move_a_transaction_that_has_moved_again_since(): void
    {
        [$first, $kept, $later] = Brand::factory()->count(3)->create();
        $transaction = Transaction::factory()->create(['brand_id' => $first->id]);

        $this->changes->run('Merged a brand', 'Claude', function (ChangeRecorder $change) use ($transaction, $first, $kept) {
            Transaction::whereKey($transaction->id)->update(['brand_id' => $kept->id]);
            $change->columnChanged(Transaction::class, 'brand_id', [$transaction->id => $first->id], $kept->id);
        });

        $transaction->update(['brand_id' => $later->id]);

        $this->expectException(CannotUndoChange::class);

        $this->changes->undo($this->lastGroup());
    }

    public function test_undo_removes_a_brand_and_the_transaction_added_with_it(): void
    {
        [$brand, $transaction] = $this->changes->run('Added 12.00 at a new brand', 'Claude', function (ChangeRecorder $change) {
            $brand = Brand::factory()->create(['name' => 'Corner Shop']);
            $change->created($brand);

            $transaction = Transaction::factory()->create(['brand_id' => $brand->id]);
            $change->created($transaction);

            return [$brand, $transaction];
        });

        $this->changes->undo($this->lastGroup());

        $this->assertNull(Brand::find($brand->id));
        $this->assertNull(Transaction::find($transaction->id));
    }

    public function test_undo_keeps_a_brand_it_added_once_other_transactions_use_it(): void
    {
        $brand = $this->changes->run('Added a brand', 'Claude', function (ChangeRecorder $change) {
            $brand = Brand::factory()->create(['name' => 'Corner Shop']);
            $change->created($brand);

            return $brand;
        });

        // Added in the app afterwards
        Transaction::factory()->create(['brand_id' => $brand->id]);

        try {
            $this->changes->undo($this->lastGroup());
            $this->fail('Undo should have refused');
        } catch (CannotUndoChange $e) {
            $this->assertStringContainsString('used by other transactions', $e->getMessage());
        }

        $this->assertNotNull(Brand::find($brand->id));
        $this->assertSame(1, Transaction::where('brand_id', $brand->id)->count());
    }

    public function test_undo_refuses_to_bring_back_a_transaction_once_its_brand_is_deleted(): void
    {
        $brand = Brand::factory()->create(['name' => 'Corner Shop']);
        $transaction = Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 20]);

        $this->changes->run('Deleted a transaction', 'Claude', function (ChangeRecorder $change) use ($transaction) {
            $change->deleted($transaction);
            DB::table('transactions')->where('id', $transaction->id)->delete();
        });

        // The owner deletes the brand on the Brands page afterwards
        DB::table('brands')->where('id', $brand->id)->delete();

        try {
            $this->changes->undo($this->lastGroup());
            $this->fail('Undo should have refused');
        } catch (CannotUndoChange $e) {
            $this->assertStringContainsString('deleted since', $e->getMessage());
        }

        $this->assertNull(Transaction::find($transaction->id));
    }

    public function test_undo_refuses_a_brand_recategorization_once_the_old_category_is_deleted(): void
    {
        $coffee = Category::factory()->create(['name' => 'Coffee']);
        $dining = Category::factory()->create(['name' => 'Dining']);
        $brand = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $coffee->id]);

        $this->changes->run('Recategorized a brand', 'Claude', function (ChangeRecorder $change) use ($brand, $dining) {
            $before = $brand->getAttributes();
            $brand->update(['category_id' => $dining->id]);
            $change->updated($brand->fresh(), $before);
        });

        // Coffee is now empty, so the owner deletes it
        DB::table('categories')->where('id', $coffee->id)->delete();

        try {
            $this->changes->undo($this->lastGroup());
            $this->fail('Undo should have refused');
        } catch (CannotUndoChange $e) {
            $this->assertStringContainsString('deleted since', $e->getMessage());
        }

        $this->assertSame($dining->id, (int) $brand->fresh()->category_id);
    }

    public function test_undo_still_works_for_a_merge_recorded_as_delete_brand_before_move_transactions(): void
    {
        $category = Category::factory()->create(['name' => 'Coffee']);
        $kept = Brand::factory()->create(['name' => 'Keepers', 'category_id' => $category->id]);
        $duplicate = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $category->id]);
        $transaction = Transaction::factory()->create(['brand_id' => $duplicate->id]);

        $this->changes->run('Merged two brands', 'Claude', function (ChangeRecorder $change) use ($duplicate, $kept, $transaction) {
            $change->deleted($duplicate);
            DB::table('brands')->where('id', $duplicate->id)->delete();

            Transaction::whereKey($transaction->id)->update(['brand_id' => $kept->id]);
            $change->columnChanged(Transaction::class, 'brand_id', [$transaction->id => $duplicate->id], $kept->id);
        });

        $this->changes->undo($this->lastGroup());

        $this->assertSame($duplicate->id, (int) $transaction->fresh()->brand_id);
        $this->assertSame('Corner Shop', Brand::find($duplicate->id)?->name);
    }

    public function test_same_treats_differently_formatted_json_as_equal(): void
    {
        $this->assertTrue(ChangeLog::same('["A", "B"]', '["A","B"]'));
        $this->assertTrue(ChangeLog::same('{"b": 1, "a": 2}', '{"a":2,"b":1}'));
    }

    public function test_undo_removes_a_created_brand_even_when_mysql_reformats_its_aliases(): void
    {
        $brand = $this->changes->run('Added a brand', 'Claude', function (ChangeRecorder $change) {
            $brand = Brand::factory()->create(['name' => 'Corner Shop', 'aliases' => ['CORNER SHP', 'CRNR SHOP']]);
            $change->created($brand);

            return $brand;
        });

        // MySQL stores JSON in normal form (a space after each comma); fake that here since SQLite keeps it verbatim
        DB::table('brands')->where('id', $brand->id)->update(['aliases' => '["CORNER SHP", "CRNR SHOP"]']);

        $this->changes->undo($this->lastGroup());

        $this->assertNull(Brand::find($brand->id));
    }

    public function test_undo_removes_plain_rows_it_created_before_their_budget(): void
    {
        $groceries = Category::factory()->create(['name' => 'Groceries']);
        $dining = Category::factory()->create(['name' => 'Dining']);

        $budget = $this->changes->run('Created a budget', 'Claude', function (ChangeRecorder $change) use ($groceries, $dining) {
            $budget = Budget::factory()->create(['name' => 'Food']);
            $change->created($budget);

            $budget->categories()->attach([$groceries->id, $dining->id]);
            $change->rowsCreated('budget_category', DB::table('budget_category')->where('budget_id', $budget->id)->get()->all());

            return $budget;
        });

        // The pivot rows are removed first, so the budget is free to go (a real foreign key points at it)
        $this->changes->undo($this->lastGroup());

        $this->assertNull(Budget::find($budget->id));
        $this->assertSame(0, DB::table('budget_category')->count());
        $this->assertNotNull(Category::find($groceries->id));
    }

    public function test_undo_puts_back_plain_rows_it_deleted_with_their_ids(): void
    {
        [$budget, $rows] = $this->budgetWithCategories();

        $this->changes->run('Deleted a budget', 'Claude', function (ChangeRecorder $change) use ($budget, $rows) {
            DB::table('budget_category')->where('budget_id', $budget->id)->delete();
            $budget->delete();

            // Recorded parent first on purpose: undo brings plain rows back after the models either way
            $change->deleted($budget);
            $change->rowsDeleted('budget_category', $rows);
        });

        $this->assertSame(0, DB::table('budget_category')->count());

        $this->changes->undo($this->lastGroup());

        $this->assertSame('Food', Budget::find($budget->id)?->name);
        $this->assertEquals($rows, DB::table('budget_category')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
    }

    public function test_undo_puts_back_plain_rows_detached_from_a_budget_that_stayed(): void
    {
        [$budget, $rows] = $this->budgetWithCategories();

        $this->changes->run('Changed a budget\'s categories', 'Claude', function (ChangeRecorder $change) use ($rows) {
            DB::table('budget_category')->where('id', $rows[1]['id'])->delete();
            $change->rowsDeleted('budget_category', [$rows[1]]);
        });

        $this->changes->undo($this->lastGroup());

        $this->assertEquals($rows, DB::table('budget_category')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
    }

    public function test_undo_refuses_to_put_back_plain_rows_once_their_budget_is_deleted(): void
    {
        [$budget, $rows] = $this->budgetWithCategories();

        $this->changes->run('Changed a budget\'s categories', 'Claude', function (ChangeRecorder $change) use ($budget, $rows) {
            DB::table('budget_category')->where('budget_id', $budget->id)->delete();
            $change->rowsDeleted('budget_category', $rows);
        });

        // The owner deletes the budget in the app afterwards
        $budget->delete();

        try {
            $this->changes->undo($this->lastGroup());
            $this->fail('Undo should have refused');
        } catch (CannotUndoChange $e) {
            $this->assertSame("Budget {$budget->id} has been deleted since, so Budget Category {$rows[0]['id']} can't come back.", $e->getMessage());
        }

        $this->assertSame(0, DB::table('budget_category')->count());
        $this->assertNull($this->changes->latest(1)->first()->getProperty('undone_at'));
    }

    public function test_undo_refuses_to_put_back_plain_rows_once_one_of_their_categories_is_deleted(): void
    {
        [$budget, $rows] = $this->budgetWithCategories();

        $this->changes->run('Deleted a budget', 'Claude', function (ChangeRecorder $change) use ($budget, $rows) {
            DB::table('budget_category')->where('budget_id', $budget->id)->delete();
            $change->rowsDeleted('budget_category', $rows);
            $change->deleted($budget);
            $budget->delete();
        });

        // Dining goes in the app afterwards
        DB::table('categories')->where('id', $rows[1]['category_id'])->delete();

        try {
            $this->changes->undo($this->lastGroup());
            $this->fail('Undo should have refused');
        } catch (CannotUndoChange $e) {
            $this->assertStringContainsString("Category {$rows[1]['category_id']} has been deleted since", $e->getMessage());
        }

        // Rolled back whole: neither the budget nor the row whose category is still there came back
        $this->assertNull(Budget::find($budget->id));
        $this->assertSame(0, DB::table('budget_category')->count());
        $this->assertNull($this->changes->latest(1)->first()->getProperty('undone_at'));
    }

    public function test_undo_refuses_to_put_back_a_plain_row_that_is_already_back(): void
    {
        [$budget, $rows] = $this->budgetWithCategories();

        $this->changes->run('Changed a budget\'s categories', 'Claude', function (ChangeRecorder $change) use ($rows) {
            DB::table('budget_category')->where('id', $rows[0]['id'])->delete();
            $change->rowsDeleted('budget_category', [$rows[0]]);
        });

        DB::table('budget_category')->insert($rows[0]);

        $this->expectException(CannotUndoChange::class);
        $this->expectExceptionMessage("Budget Category {$rows[0]['id']} is already back.");

        $this->changes->undo($this->lastGroup());
    }

    public function test_undo_refuses_to_put_back_a_plain_row_that_would_count_a_pair_already_counted(): void
    {
        [$budget, $rows] = $this->budgetWithCategories();

        $this->changes->run('Changed a budget\'s categories', 'Claude', function (ChangeRecorder $change) use ($rows) {
            DB::table('budget_category')->where('id', $rows[0]['id'])->delete();
            $change->rowsDeleted('budget_category', [$rows[0]]);
        });

        // Groceries goes back onto the budget in the app since, as a new row
        $newRowId = DB::table('budget_category')->insertGetId([
            'budget_id' => $rows[0]['budget_id'],
            'category_id' => $rows[0]['category_id'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->changes->undo($this->lastGroup());
            $this->fail('Undo should have refused');
        } catch (CannotUndoChange $e) {
            $this->assertSame("Budget {$budget->id} counts Category {$rows[0]['category_id']} again since.", $e->getMessage());
        }

        // Nothing inserted: the old row is still gone, only the new one with the same pair is there
        $this->assertNull(DB::table('budget_category')->where('id', $rows[0]['id'])->first());
        $this->assertSame(2, DB::table('budget_category')->count());
        $this->assertNotNull(DB::table('budget_category')->where('id', $newRowId)->first());
        $this->assertNull($this->changes->latest(1)->first()->getProperty('undone_at'));
    }

    /**
     * The bug this guards: undoing an older change that replaced a budget's categories could bring back a
     * pivot row for a category a later change already re-added, double counting that category's spending.
     */
    public function test_undo_refuses_an_older_category_change_once_a_later_one_counts_the_same_pair(): void
    {
        $this->connect('Claude');
        $groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $dining = Category::factory()->create(['name' => 'Dining', 'type' => Category::EXPENSES]);
        $budget = Budget::factory()->create(['name' => 'Food', 'reoccurrence' => Budget::MONTHLY, 'period' => 1, 'start_at' => '2026-12-01 00:00:00']);
        $budget->categories()->attach($groceries->id);

        // Change 1: Food counts Dining only now, so Groceries' row (5) is deleted and Dining's (9) created
        $change1 = $this->value(
            HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'categories' => ['Dining']])->assertOk(),
            'change.group'
        );

        // Change 2: Food counts Dining and Groceries again, so a fresh row (10) is created for Groceries
        HisabiServer::tool(UpdateBudget::class, ['id' => $budget->id, 'categories' => ['Dining', 'Groceries']])->assertOk();

        try {
            $this->changes->undo($change1);
            $this->fail('Undo should have refused');
        } catch (CannotUndoChange $e) {
            $this->assertSame("Budget {$budget->id} counts Category {$groceries->id} again since.", $e->getMessage());
        }

        $pivot = DB::table('budget_category')->where('budget_id', $budget->id)->get();
        $this->assertCount(2, $pivot);
        $this->assertEqualsCanonicalizing([$groceries->id, $dining->id], $pivot->pluck('category_id')->all());
    }

    public function test_a_plain_row_is_recorded_with_its_id(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->changes->run('Changed a budget\'s categories', 'Claude', fn (ChangeRecorder $change) => $change->rowsDeleted('budget_category', [['budget_id' => 1, 'category_id' => 2]]));
    }

    public function test_no_plain_rows_is_no_change(): void
    {
        $this->changes->run('Changed nothing', 'Claude', function (ChangeRecorder $change) {
            $change->rowsCreated('budget_category', []);
            $change->rowsDeleted('budget_category', []);
        });

        $this->assertCount(0, $this->changes->latest());
    }

    /**
     * A budget counting Groceries and Dining, with its two budget_category rows as the database holds them.
     *
     * @return array{0: Budget, 1: array<int, array<string, mixed>>}
     */
    private function budgetWithCategories(): array
    {
        $budget = Budget::factory()->create(['name' => 'Food']);
        $groceries = Category::factory()->create(['name' => 'Groceries']);
        $dining = Category::factory()->create(['name' => 'Dining']);

        DB::table('budget_category')->insert([
            ['budget_id' => $budget->id, 'category_id' => $groceries->id, 'created_at' => '2026-11-01 08:00:00', 'updated_at' => '2026-11-01 08:00:00'],
            ['budget_id' => $budget->id, 'category_id' => $dining->id, 'created_at' => null, 'updated_at' => null],
        ]);

        return [$budget->fresh(), DB::table('budget_category')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()];
    }
}
