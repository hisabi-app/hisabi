<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\AddTransaction;
use App\Domains\AI\Mcp\Tools\ConfirmDelete;
use App\Domains\AI\Mcp\Tools\DeleteTransaction;
use App\Domains\AI\Mcp\Tools\UndoChange;
use App\Domains\AI\Mcp\Tools\UpdateTransaction;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use App\Domains\Transfer\Services\TransferService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Tests\TestCase;

/**
 * Recording money from an AI app: adding, changing and deleting transactions (deletes in two steps),
 * each logged as a change named after the app, and undone exactly.
 */
class TransactionToolsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Client $claude;
    private Category $groceries;
    private Brand $cornerShop;
    private Brand $greenBakery;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->claude = $this->connect('Claude');
        $this->groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $this->cornerShop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $this->groceries->id]);
        $this->greenBakery = Brand::factory()->create(['name' => 'Green Bakery', 'category_id' => $this->groceries->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_adds_a_transaction_at_the_brand_it_matches(): void
    {
        $response = HisabiServer::tool(AddTransaction::class, ['amount' => 45, 'brand' => 'corner shop downtown', 'date' => '2026-12-03', 'note' => 'Birthday cake'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'transaction.date' => '2026-12-03',
                'transaction.amount' => 45,
                'transaction.brand' => 'Corner Shop',
                'transaction.category' => 'Groceries',
                'transaction.type' => 'expenses',
                'transaction.note' => 'Birthday cake',
                'new_brand' => false,
                'change.summary' => 'Added 45.00 at Corner Shop',
                'currency' => 'AED',
            ]);

        $transaction = Transaction::sole();
        $this->assertSame($this->value($response, 'transaction.id'), $transaction->id);
        $this->assertSame($this->cornerShop->id, (int) $transaction->brand_id);
        $this->assertSame('2026-12-03 00:00:00', $transaction->created_at->format('Y-m-d H:i:s'));
        $this->assertSame(2, Brand::count());

        $change = $this->lastChange();
        $this->assertSame('Added 45.00 at Corner Shop', $change->description);
        $this->assertSame('Claude', $change->getProperty('app'));
        $this->assertSame($this->value($response, 'change.group'), $change->getProperty('group'));
    }

    public function test_an_income_brands_transaction_is_money_in(): void
    {
        $salary = Brand::factory()->create(['name' => 'Salary', 'category_id' => Category::factory()->create(['name' => 'Pay', 'type' => Category::INCOME])->id]);

        HisabiServer::tool(AddTransaction::class, ['amount' => 9000, 'brand' => 'Salary', 'date' => '2026-12-01'])->assertOk();
        HisabiServer::tool(AddTransaction::class, ['amount' => 45, 'brand' => 'Corner Shop', 'date' => '2026-12-02'])->assertOk();

        $this->assertSame(Transaction::IN, Transaction::where('brand_id', $salary->id)->sole()->direction);
        $this->assertSame(Transaction::OUT, Transaction::where('brand_id', $this->cornerShop->id)->sole()->direction);
    }

    public function test_a_brand_it_does_not_know_is_made_new_without_a_category(): void
    {
        HisabiServer::tool(AddTransaction::class, ['amount' => 1234.5, 'brand' => 'Sunrise Florist', 'date' => '2026-12-03'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'transaction.brand' => 'Sunrise Florist',
                'transaction.category' => null,
                'transaction.type' => null,
                'new_brand' => true,
                'change.summary' => 'Added 1,234.50 at Sunrise Florist',
            ])
            ->assertStructuredContentPath('new_brand_note', fn (string $note) => str_contains($note, 'Needs you'));

        $brand = Brand::query()->where('name', 'Sunrise Florist')->sole();
        $this->assertNull($brand->category_id);
        $this->assertSame($brand->id, (int) Transaction::sole()->brand_id);
        $this->assertSame('Added 1,234.50 at Sunrise Florist', $this->lastChange()->description);
    }

    public function test_the_day_is_required_and_never_in_the_future(): void
    {
        // Omitting it would land the transaction on the server's UTC day, not the owner's: refused instead
        HisabiServer::tool(AddTransaction::class, ['amount' => 10, 'brand' => 'Corner Shop'])
            ->assertHasErrors(["Give the day it happened, YYYY-MM-DD, in the owner's local calendar."]);

        HisabiServer::tool(AddTransaction::class, ['amount' => 10, 'brand' => 'Corner Shop', 'date' => '2026-12-22'])
            ->assertHasErrors(['2026-12-22 is in the future.']);

        // 22:00 UTC is already the 21st east of UTC, where the owner's days may be
        Carbon::setTestNow('2026-12-20 22:00:00');

        HisabiServer::tool(AddTransaction::class, ['amount' => 10, 'brand' => 'Corner Shop', 'date' => '2026-12-21'])
            ->assertOk()
            ->assertStructuredContentPath('transaction.date', '2026-12-21');

        $this->assertSame(1, Transaction::count());
    }

    public function test_a_brand_name_shared_by_several_categories_picks_the_given_categorys_own(): void
    {
        $transport = Category::factory()->create(['name' => 'Transport', 'type' => Category::EXPENSES]);
        Brand::factory()->create(['name' => 'Others', 'category_id' => $this->groceries->id]);
        $transportOthers = Brand::factory()->create(['name' => 'Others', 'category_id' => $transport->id]);

        HisabiServer::tool(AddTransaction::class, ['amount' => 30, 'brand' => 'Others', 'category' => 'Transport', 'date' => '2026-12-03'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.brand' => 'Others', 'transaction.category' => 'Transport']);

        $this->assertSame($transportOthers->id, (int) Transaction::sole()->brand_id);
    }

    public function test_a_brand_name_shared_by_several_categories_is_refused_without_a_category(): void
    {
        // Groceries' Others is older than Transport's: without a category the oldest would silently win
        Brand::factory()->create(['name' => 'Others', 'category_id' => $this->groceries->id]);
        $transport = Category::factory()->create(['name' => 'Transport', 'type' => Category::EXPENSES]);
        Brand::factory()->create(['name' => 'Others', 'category_id' => $transport->id]);

        HisabiServer::tool(AddTransaction::class, ['amount' => 30, 'brand' => 'Others', 'date' => '2026-12-03'])
            ->assertHasErrors(['Others is in Groceries and Transport']);

        $this->assertSame(0, Transaction::count());
    }

    public function test_a_new_brand_too_short_wildcard_shaped_or_close_to_an_existing_one_is_refused(): void
    {
        Brand::factory()->create(['name' => 'du Telecom']);
        Brand::factory()->create(['name' => 'SPAR EXPRESS MARINA']);

        // Too short to safely name a new brand at all, regardless of "du Telecom"
        HisabiServer::tool(AddTransaction::class, ['amount' => 20, 'brand' => 'du', 'date' => '2026-12-03'])
            ->assertHasErrors(['too short']);
        HisabiServer::tool(AddTransaction::class, ['amount' => 20, 'brand' => 'Spa', 'date' => '2026-12-03'])
            ->assertHasErrors(['SPAR EXPRESS MARINA']);
        HisabiServer::tool(AddTransaction::class, ['amount' => 20, 'brand' => 'Corner * Shop', 'date' => '2026-12-03'])
            ->assertHasErrors(['brand name']);

        $this->assertSame(0, Transaction::count());
        $this->assertSame(4, Brand::count());
    }

    public function test_a_safe_new_brand_name_is_still_made(): void
    {
        HisabiServer::tool(AddTransaction::class, ['amount' => 20, 'brand' => 'KFC', 'date' => '2026-12-03'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.brand' => 'KFC', 'new_brand' => true]);

        $this->assertSame(3, Brand::count());
    }

    public function test_an_existing_short_brand_still_matches(): void
    {
        $du = Brand::factory()->create(['name' => 'du']);

        HisabiServer::tool(AddTransaction::class, ['amount' => 20, 'brand' => 'du', 'date' => '2026-12-03'])
            ->assertOk()
            ->assertStructuredContentPath('new_brand', false);

        $this->assertSame($du->id, (int) Transaction::sole()->brand_id);
    }

    public function test_add_transaction_refuses_what_it_cannot_record(): void
    {
        foreach ([
            [['brand' => 'Corner Shop'], 'Give the amount'],
            [['amount' => 0, 'brand' => 'Corner Shop'], 'The amount is a positive number'],
            [['amount' => -45, 'brand' => 'Corner Shop'], 'The amount is a positive number'],
            [['amount' => 'lots', 'brand' => 'Corner Shop'], 'The amount is a positive number'],
            [['amount' => 45], 'Give the brand'],
            [['amount' => 45, 'brand' => '   '], 'Give the brand'],
            [['amount' => 45, 'brand' => Str::repeat('A', 256)], 'The brand name is too long'],
            [['amount' => 45, 'brand' => 'Corner Shop'], 'Give the day it happened'],
            [['amount' => 45, 'brand' => 'Corner Shop', 'date' => '2026/12/03'], 'Dates must be YYYY-MM-DD'],
            [['amount' => 45, 'brand' => 'Corner Shop', 'date' => '2026-02-30'], 'Dates must be YYYY-MM-DD'],
            [['amount' => 45, 'brand' => 'Corner Shop', 'date' => '2026-12-03', 'note' => Str::repeat('a', 1001)], 'The note is too long'],
        ] as [$arguments, $error]) {
            HisabiServer::tool(AddTransaction::class, $arguments)->assertHasErrors([$error]);
        }

        $this->assertSame(0, Transaction::count());
        $this->assertSame(2, Brand::count());
        $this->assertNull($this->lastChange());
    }

    public function test_undoing_an_added_transaction_and_its_new_brand_restores_everything(): void
    {
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(AddTransaction::class, ['amount' => 12.5, 'brand' => 'Sunrise Florist', 'date' => '2026-12-03'])->assertOk(), 'change.group');

        $this->assertSame(1, Transaction::count());
        $this->assertSame(3, Brand::count());

        HisabiServer::tool(UndoChange::class, ['group' => $group])
            ->assertOk()
            ->assertStructuredContentPaths(['undone.group' => $group, 'undone.summary' => 'Added 12.50 at Sunrise Florist', 'undone.app' => 'Claude'])
            ->assertStructuredContentPath('undone.undone_at', fn ($at) => is_string($at));

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_changing_the_amount(): void
    {
        $transaction = $this->transaction($this->cornerShop, 120);

        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'amount' => 125])
            ->assertOk()
            ->assertStructuredContentPaths([
                'transaction.id' => $transaction->id,
                'transaction.amount' => 125,
                'transaction.brand' => 'Corner Shop',
                'changed' => true,
                'new_brand' => false,
                'change.summary' => 'Changed 120.00 at Corner Shop to 125.00',
                'currency' => 'AED',
            ]);

        $this->assertEquals(125, $transaction->fresh()->amount);
        $this->assertSame('Changed 120.00 at Corner Shop to 125.00', $this->lastChange()->description);
        $this->assertSame('Claude', $this->lastChange()->getProperty('app'));
    }

    public function test_moving_a_transaction_to_another_brand(): void
    {
        $transaction = $this->transaction($this->cornerShop, 45);

        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'brand' => 'Green Bakery'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.brand' => 'Green Bakery', 'change.summary' => 'Moved 45.00 from Corner Shop to Green Bakery']);

        $this->assertSame($this->greenBakery->id, (int) $transaction->fresh()->brand_id);
    }

    public function test_moving_to_a_brand_name_shared_by_several_categories_picks_the_given_categorys_own(): void
    {
        $transport = Category::factory()->create(['name' => 'Transport', 'type' => Category::EXPENSES]);
        Brand::factory()->create(['name' => 'Others', 'category_id' => $this->groceries->id]);
        $transportOthers = Brand::factory()->create(['name' => 'Others', 'category_id' => $transport->id]);
        $transaction = $this->transaction($this->cornerShop, 45);

        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'brand' => 'Others', 'category' => 'Transport'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.brand' => 'Others', 'transaction.category' => 'Transport']);

        $this->assertSame($transportOthers->id, (int) $transaction->fresh()->brand_id);
    }

    public function test_moving_to_a_brand_name_shared_by_several_categories_is_refused_without_a_category(): void
    {
        Brand::factory()->create(['name' => 'Others', 'category_id' => $this->groceries->id]);
        $transport = Category::factory()->create(['name' => 'Transport', 'type' => Category::EXPENSES]);
        Brand::factory()->create(['name' => 'Others', 'category_id' => $transport->id]);
        $transaction = $this->transaction($this->cornerShop, 45);

        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'brand' => 'Others'])
            ->assertHasErrors(['Others is in Groceries and Transport']);

        $this->assertSame($this->cornerShop->id, (int) $transaction->fresh()->brand_id);
    }

    public function test_a_category_without_a_brand_is_refused(): void
    {
        $transaction = $this->transaction($this->cornerShop, 45);

        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'category' => 'Groceries'])
            ->assertHasErrors(['Give the brand with the category.']);

        $this->assertSame($this->cornerShop->id, (int) $transaction->fresh()->brand_id);
        $this->assertNull($this->lastChange());
    }

    public function test_update_transaction_applies_the_same_new_brand_guard(): void
    {
        Brand::factory()->create(['name' => 'SPAR EXPRESS MARINA']);
        $transaction = $this->transaction($this->cornerShop, 45);

        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'brand' => 'Spa'])
            ->assertHasErrors(['SPAR EXPRESS MARINA']);

        $this->assertSame($this->cornerShop->id, (int) $transaction->fresh()->brand_id);
        $this->assertSame(3, Brand::count());
    }

    public function test_changing_and_clearing_the_note(): void
    {
        $transaction = $this->transaction($this->cornerShop, 45, ['note' => 'Lunch']);

        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'note' => 'Team lunch'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.note' => 'Team lunch', 'change.summary' => 'Changed the note on 45.00 at Corner Shop']);

        // An empty note clears it; one not given (or null) stays
        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'amount' => 50, 'note' => null])->assertOk();
        $this->assertSame('Team lunch', $transaction->fresh()->note);

        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'note' => ''])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.note' => null, 'change.summary' => 'Changed the note on 50.00 at Corner Shop']);

        $this->assertNull($transaction->fresh()->note);
    }

    public function test_moving_a_transaction_to_another_day(): void
    {
        $transaction = $this->transaction($this->cornerShop, 45, ['created_at' => '2026-12-03 18:42:05']);

        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'date' => '2026-12-05'])
            ->assertOk()
            ->assertStructuredContentPaths(['transaction.date' => '2026-12-05', 'change.summary' => 'Moved 45.00 at Corner Shop to 5 Dec']);

        $this->assertSame('2026-12-05 00:00:00', $transaction->fresh()->created_at->format('Y-m-d H:i:s'));
    }

    public function test_the_same_day_keeps_its_time_and_changes_nothing(): void
    {
        $transaction = $this->transaction($this->cornerShop, 45, ['created_at' => '2026-12-03 18:42:05']);

        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'date' => '2026-12-03', 'brand' => 'Corner Shop'])
            ->assertOk()
            ->assertStructuredContentPaths(['changed' => false, 'transaction.date' => '2026-12-03'])
            ->assertStructuredContentMissingPath('change');

        $this->assertSame('2026-12-03 18:42:05', $transaction->fresh()->created_at->format('Y-m-d H:i:s'));
        $this->assertNull($this->lastChange());
    }

    public function test_several_changes_at_once_with_a_new_brand(): void
    {
        $transaction = $this->transaction($this->cornerShop, 120, ['created_at' => '2025-11-30 09:00:00']);

        HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'amount' => 125, 'brand' => 'Sunrise Florist', 'date' => '2025-12-01'])
            ->assertOk()
            ->assertStructuredContentPaths([
                'transaction.brand' => 'Sunrise Florist',
                'new_brand' => true,
                'change.summary' => 'Changed 120.00 at Corner Shop to 125.00 at Sunrise Florist on 1 Dec 2025',
            ])
            ->assertStructuredContentPath('new_brand_note', fn (string $note) => str_contains($note, 'Sunrise Florist is a new brand'));
    }

    public function test_update_refuses_an_unknown_id_nothing_to_change_and_bad_values(): void
    {
        $transaction = $this->transaction($this->cornerShop, 45);

        foreach ([
            [['id' => 999, 'amount' => 50], 'No transaction has id 999. find_transactions gives the ids.'],
            [['amount' => 50], 'Give the transaction\'s id'],
            [['id' => $transaction->id], 'Give at least one of amount, brand, date, note, account or direction to change.'],
            [['id' => $transaction->id, 'amount' => '', 'brand' => ' '], 'Give at least one of amount, brand, date, note, account or direction to change.'],
            [['id' => $transaction->id, 'amount' => -5], 'The amount is a positive number'],
            [['id' => $transaction->id, 'date' => '2027-01-01'], '2027-01-01 is in the future.'],
        ] as [$arguments, $error]) {
            HisabiServer::tool(UpdateTransaction::class, $arguments)->assertHasErrors([$error]);
        }

        // An unknown id makes no brand on the way
        HisabiServer::tool(UpdateTransaction::class, ['id' => 999, 'brand' => 'Sunrise Florist'])->assertHasErrors(['No transaction has id 999']);

        $this->assertEquals(45, $transaction->fresh()->amount);
        $this->assertSame(2, Brand::count());
        $this->assertNull($this->lastChange());
    }

    public function test_undoing_an_update_that_made_a_new_brand_restores_everything(): void
    {
        $transaction = $this->transaction($this->cornerShop, 120, ['note' => null]);
        $before = $this->snapshot();
        $this->travel(5)->minutes();

        $group = $this->value(
            HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'amount' => 125, 'brand' => 'Sunrise Florist', 'note' => 'Flowers'])->assertOk(),
            'change.group'
        );

        $this->assertSame('Sunrise Florist', $transaction->fresh()->brand->name);

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_delete_transaction_changes_nothing_and_gives_a_confirmation_id(): void
    {
        $transaction = $this->transaction($this->cornerShop, 45, ['created_at' => '2026-12-03 18:42:05']);

        $response = HisabiServer::tool(DeleteTransaction::class, ['id' => $transaction->id])
            ->assertOk()
            ->assertStructuredContentPaths([
                'would_delete' => '45.00 at Corner Shop on 2026-12-03',
                'transaction.id' => $transaction->id,
                'expires_at' => now()->addMinutes(10)->toIso8601String(),
            ])
            ->assertStructuredContentPath('next', fn (string $next) => str_contains($next, 'Ask the person'));

        $this->assertTrue(Str::isUuid($this->value($response, 'confirmation_id')));
        $this->assertNotNull($transaction->fresh());
        $this->assertNull($this->lastChange());
    }

    public function test_delete_transaction_refuses_an_unknown_id(): void
    {
        HisabiServer::tool(DeleteTransaction::class, ['id' => 999])->assertHasErrors(['No transaction has id 999.']);
        HisabiServer::tool(DeleteTransaction::class, [])->assertHasErrors(['Give the transaction\'s id']);
    }

    // B2: deleting one side of a transfer would leave the other leg behind, so a later settle could pay it again
    public function test_delete_transaction_refuses_a_leg_at_preview_with_no_confirmation_id(): void
    {
        $transfer = app(TransferService::class)->create(
            Account::factory()->create(['name' => 'Everyday'])->id,
            Account::factory()->create(['name' => 'Savings'])->id,
            100,
            null,
            '2026-12-03'
        );

        HisabiServer::tool(DeleteTransaction::class, ['id' => $transfer->out_transaction_id])
            ->assertHasErrors(["This is one side of a transfer between your accounts, which is deleted whole: call delete_transfer with transaction_id {$transfer->out_transaction_id}"]);

        // Refused before PendingDeletes::hold(), so no confirmation id was ever handed out for this leg
        $this->assertNotNull(Transaction::find($transfer->out_transaction_id));
        $this->assertNull($this->lastChange());
    }

    public function test_confirm_delete_deletes_it_once(): void
    {
        $transaction = $this->transaction($this->cornerShop, 45, ['created_at' => '2026-12-03 18:42:05']);
        $confirmation = $this->askToDelete($transaction);

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertOk()
            ->assertStructuredContentPaths(['deleted' => '45.00 at Corner Shop on 2026-12-03', 'change.summary' => 'Deleted 45.00 at Corner Shop (3 Dec)']);

        $this->assertNull($transaction->fresh());
        $this->assertSame('Deleted 45.00 at Corner Shop (3 Dec)', $this->lastChange()->description);
        $this->assertSame('Claude', $this->lastChange()->getProperty('app'));

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertHasErrors(['That confirmation id is unknown, has expired (ids last 10 minutes), or was used already.']);
        $this->assertCount(1, app(ChangeLog::class)->latest());
    }

    public function test_confirm_delete_refuses_another_apps_confirmation_id(): void
    {
        $transaction = $this->transaction($this->cornerShop, 45);
        $confirmation = $this->askToDelete($transaction);

        $this->connect('ChatGPT');
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])->assertHasErrors(['That confirmation id is unknown']);
        $this->assertNotNull($transaction->fresh());

        // Trying it didn't use it up for the app that asked
        $this->actAs($this->claude);
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])->assertOk();
        $this->assertNull($transaction->fresh());
    }

    public function test_confirm_delete_refuses_an_expired_confirmation_id(): void
    {
        $transaction = $this->transaction($this->cornerShop, 45);
        $confirmation = $this->askToDelete($transaction);

        $this->travel(11)->minutes();

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])->assertHasErrors(['has expired']);
        $this->assertNotNull($transaction->fresh());
        $this->assertNull($this->lastChange());
    }

    public function test_confirm_delete_refuses_an_unknown_id(): void
    {
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => (string) Str::uuid()])->assertHasErrors(['That confirmation id is unknown']);
        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => 'not-an-id'])->assertHasErrors(['That confirmation id is unknown']);
        HisabiServer::tool(ConfirmDelete::class, [])->assertHasErrors(['Give the confirmation id']);
    }

    public function test_confirm_delete_refuses_a_transaction_that_changed_since_it_was_described(): void
    {
        $transaction = $this->transaction($this->cornerShop, 45);
        $confirmation = $this->askToDelete($transaction);

        // Edited in the app before the person agreed
        $transaction->update(['amount' => 54]);

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertHasErrors(["That transaction has changed since: it's now 54.00 at Corner Shop on 2026-12-20."]);
        $this->assertNotNull($transaction->fresh());
        $this->assertNull($this->lastChange());
    }

    // B2: it may have become a leg after the preview (linked into a transfer in Hisabi in the meantime); confirm
    // must refuse too, or a later settle could pay the same card twice
    public function test_confirm_delete_refuses_once_the_transaction_became_a_leg_since_the_preview(): void
    {
        $transaction = $this->transaction($this->cornerShop, 45, ['created_at' => '2026-12-03 18:42:05']);
        $confirmation = $this->askToDelete($transaction);

        $account = Account::factory()->create(['name' => 'Everyday']);
        $other = Account::factory()->create(['name' => 'Savings']);
        $counterpart = Transaction::factory()->create([
            'account_id' => $other->id,
            'direction' => Transaction::IN,
            'amount' => 45,
            'brand_id' => null,
            'created_at' => $transaction->created_at,
        ]);
        $transaction->update(['account_id' => $account->id]);
        app(TransferService::class)->link($transaction->id, $counterpart->id);

        HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $confirmation])
            ->assertHasErrors(["call delete_transfer with transaction_id {$transaction->id}"]);

        $this->assertNotNull($transaction->fresh());
        $this->assertTrue($transaction->fresh()->isLeg());
        $this->assertNotNull(Transfer::sole());
        $this->assertNull($this->lastChange());
    }

    public function test_undoing_a_confirmed_delete_brings_the_transaction_back_for_its_sms(): void
    {
        $transaction = $this->transaction($this->cornerShop, 45, ['created_at' => '2026-12-03 18:42:05', 'note' => 'From the bank']);
        $sms = Sms::factory()->create(['body' => 'Purchase of AED 45.00 at CORNER SHOP', 'transaction_id' => $transaction->id]);
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($transaction)])->assertOk(), 'change.group');

        // Deleting a transaction leaves its SMS as it is (TransactionService::delete() doesn't touch it)
        $this->assertNull($transaction->fresh());
        $this->assertSame($transaction->id, (int) $sms->fresh()->transaction_id);

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
        $this->assertSame($transaction->id, $sms->fresh()->transaction->id);
    }

    public function test_undoing_a_delete_is_refused_once_the_transactions_account_is_gone(): void
    {
        $account = Account::factory()->create(['name' => 'Everyday']);
        $transaction = $this->transaction($this->cornerShop, 45, ['account_id' => $account->id]);
        $group = $this->value(HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($transaction)])->assertOk(), 'change.group');
        $account->delete();

        HisabiServer::tool(UndoChange::class, ['group' => $group])
            ->assertHasErrors(["Account {$account->id} has been deleted since, so Transaction {$transaction->id} can't come back."]);
        $this->assertNull($transaction->fresh());
    }

    public function test_undoing_a_delete_ties_the_balance_check_read_from_its_sms_back_to_it(): void
    {
        $account = Account::factory()->create(['name' => 'Everyday']);
        $transaction = $this->transaction($this->cornerShop, 45, ['account_id' => $account->id, 'created_at' => '2026-12-03 18:42:05']);
        $sms = Sms::factory()->create(['transaction_id' => $transaction->id]);
        $check = BalanceCheck::create(['account_id' => $account->id, 'at' => '2026-12-03 18:42:05', 'transaction_id' => $transaction->id, 'balance' => 955, 'source' => BalanceCheck::SMS, 'sms_id' => $sms->id]);
        $before = $this->snapshot();

        $group = $this->value(HisabiServer::tool(ConfirmDelete::class, ['confirmation_id' => $this->askToDelete($transaction)])->assertOk(), 'change.group');
        $this->assertNull($check->fresh()->transaction_id);

        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertOk();

        $this->assertEquals($before, $this->snapshot());
        $this->assertSame($transaction->id, $check->fresh()->transaction_id);
    }

    private function askToDelete(Transaction $transaction): string
    {
        return $this->value(HisabiServer::tool(DeleteTransaction::class, ['id' => $transaction->id])->assertOk(), 'confirmation_id');
    }

    private function transaction(Brand $brand, float $amount, array $attributes = []): Transaction
    {
        return Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => $amount, 'created_at' => now(), 'note' => null, ...$attributes]);
    }
}
