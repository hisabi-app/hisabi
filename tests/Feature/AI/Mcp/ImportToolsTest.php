<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\ApplyImport;
use App\Domains\AI\Mcp\Tools\PreviewImport;
use App\Domains\AI\Mcp\Tools\UndoChange;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Category\Models\Category;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Passport\Client;
use Tests\TestCase;

/**
 * Importing a statement from an AI app: its lines matched against what Hisabi has (mostly transactions read from
 * SMS), so nothing is counted twice, and only the missing ones added, as one change that can be undone. Every bank,
 * merchant and amount here is made up.
 */
class ImportToolsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Client $claude;
    private Category $groceries;
    private Category $income;
    private Brand $cornerShop;
    private Brand $greenBakery;
    private Brand $salary;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->claude = $this->connect('Claude');
        $this->groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $this->income = Category::factory()->create(['name' => 'Income', 'type' => Category::INCOME]);
        $this->cornerShop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $this->groceries->id]);
        $this->greenBakery = Brand::factory()->create(['name' => 'Green Bakery', 'category_id' => $this->groceries->id]);
        $this->salary = Brand::factory()->create(['name' => 'Salary', 'category_id' => $this->income->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_lines_already_read_from_sms_are_matched_and_the_rest_are_new(): void
    {
        $shop = $this->fromSms($this->cornerShop, 45, '2026-12-03 18:42:05');
        $bakery = $this->fromSms($this->greenBakery, 12.5, '2026-12-05 08:10:00');
        $pay = $this->fromSms($this->salary, 15000, '2026-12-01 09:00:00');
        $before = $this->snapshot();

        $this->preview([
            $this->line('2026-12-03', 45, 'POS 4411 CORNER SHOP DXB'),
            $this->line('2026-12-05', 12.5, 'GREEN BAKERY 22 DUBAI'),
            $this->line('2026-12-06', 80, 'CORNER SHOP DXB'),
            $this->line('2026-12-07', 230, 'SUNRISE FLORIST LLC', ['brand' => 'Sunrise Florist']),
            $this->line('2026-12-01', 15000, 'SALARY TRANSFER ACME TRADING'),
        ])
            ->assertOk()
            ->assertStructuredContentPaths([
                'counts.matched' => 3,
                'counts.new' => 2,
                'counts.unclear' => 0,
                'ready_to_add' => 2,
                'currency' => 'AED',
                'lines.0.index' => 0,
                'lines.0.status' => 'matched',
                'lines.0.transaction.id' => $shop->id,
                'lines.0.transaction.brand' => 'Corner Shop',
                'lines.0.transaction.from_sms' => true,
                'lines.1.status' => 'matched',
                'lines.1.transaction.id' => $bakery->id,
                'lines.2.index' => 2,
                'lines.2.status' => 'new',
                'lines.2.ready' => true,
                'lines.2.brand' => 'Corner Shop',
                'lines.2.new_brand' => false,
                'lines.2.category' => 'Groceries',
                'lines.2.type' => 'expenses',
                'lines.3.status' => 'new',
                'lines.3.ready' => true,
                'lines.3.brand' => 'Sunrise Florist',
                'lines.3.new_brand' => true,
                'lines.3.category' => null,
                'lines.4.status' => 'matched',
                'lines.4.transaction.id' => $pay->id,
            ])
            ->assertStructuredContentPath('preview_id', fn ($id) => Str::isUuid($id))
            ->assertStructuredContentPath('new_brands.0', fn (string $note) => str_starts_with($note, 'Sunrise Florist is a new brand without a category'));

        // A preview writes nothing
        $this->assertEquals($before, $this->snapshot());
        $this->assertNull($this->lastChange());
    }

    public function test_a_line_matches_a_transaction_a_day_either_side(): void
    {
        $dayAfter = $this->fromSms($this->cornerShop, 45, '2026-12-03 21:00:00');
        $dayBefore = $this->fromSms($this->greenBakery, 30, '2026-12-10 07:00:00');
        // Not from an SMS, but at the brand the line names
        $sameBrand = $this->transaction($this->cornerShop, 20, '2026-12-15 12:00:00');
        $twoDaysOff = $this->fromSms($this->cornerShop, 60, '2026-12-12 12:00:00');

        $this->preview([
            $this->line('2026-12-04', 45, 'CORNER SHOP DXB'),
            $this->line('2026-12-09', 30, 'CARD PURCHASE 7781'),
            $this->line('2026-12-16', 20, 'CORNER SHOP DXB'),
            $this->line('2026-12-14', 60, 'CORNER SHOP DXB'),
        ])
            ->assertOk()
            ->assertStructuredContentPaths([
                'lines.0.status' => 'matched',
                'lines.0.transaction.id' => $dayAfter->id,
                // Its text names no brand Hisabi knows, but the transaction was read from an SMS
                'lines.1.status' => 'matched',
                'lines.1.transaction.id' => $dayBefore->id,
                'lines.2.status' => 'matched',
                'lines.2.transaction.id' => $sameBrand->id,
                'lines.2.transaction.from_sms' => false,
                // Two days apart may still be it, but not for sure
                'lines.3.status' => 'unclear',
                'lines.3.candidates.0.id' => $twoDaysOff->id,
                'lines.3.candidates.0.date' => '2026-12-12',
                'lines.3.candidates.0.amount' => 60,
                'lines.3.candidates.0.brand' => 'Corner Shop',
            ]);
    }

    public function test_an_amount_that_differs_is_new(): void
    {
        $shop = $this->fromSms($this->cornerShop, 45, '2026-12-03 18:42:05');

        $this->preview([$this->line('2026-12-03', 45.02, 'CORNER SHOP DXB')])
            ->assertOk()
            ->assertStructuredContentPaths(['lines.0.status' => 'new', 'counts.new' => 1, 'counts.matched' => 0]);

        // A cent either way is the same amount
        $this->preview([$this->line('2026-12-03', 45.01, 'CORNER SHOP DXB')])
            ->assertOk()
            ->assertStructuredContentPaths(['lines.0.status' => 'matched', 'lines.0.transaction.id' => $shop->id]);
    }

    public function test_a_hand_added_refund_is_matched_to_the_lines_positive_amount_not_added_again(): void
    {
        // A refund is stored negative on the shop's own brand (B8); the statement line for it is always positive
        $refund = $this->transaction($this->cornerShop, -120, '2026-12-03 12:00:00');

        $this->preview([$this->line('2026-12-03', 120, 'CORNER SHOP DXB')])
            ->assertOk()
            ->assertStructuredContentPaths([
                'counts.matched' => 1,
                'counts.new' => 0,
                'lines.0.status' => 'matched',
                'lines.0.transaction.id' => $refund->id,
            ]);
    }

    public function test_a_line_with_two_equally_good_candidates_is_unclear(): void
    {
        $first = $this->fromSms($this->cornerShop, 45, '2026-12-03 10:00:00');
        $second = $this->fromSms($this->cornerShop, 45, '2026-12-03 18:00:00');
        // The same amount the same day, but neither at the brand the line names nor from an SMS
        $other = $this->transaction($this->greenBakery, 18, '2026-12-08 09:00:00');

        $response = $this->preview([
            $this->line('2026-12-03', 45, 'CORNER SHOP DXB'),
            $this->line('2026-12-08', 18, 'CORNER SHOP DXB'),
        ])
            ->assertOk()
            ->assertStructuredContentPaths([
                'counts.unclear' => 2,
                'ready_to_add' => 0,
                'lines.0.status' => 'unclear',
                'lines.1.status' => 'unclear',
                'lines.1.candidates.0.id' => $other->id,
                'lines.1.candidates.0.brand' => 'Green Bakery',
            ]);

        $this->assertEqualsCanonicalizing([$first->id, $second->id], array_column($this->value($response, 'lines.0.candidates'), 'id'));

        // Unclear lines are never added
        HisabiServer::tool(ApplyImport::class, ['preview_id' => $this->value($response, 'preview_id')])
            ->assertOk()
            ->assertStructuredContentPaths(['added' => [], 'nothing_added' => 'Nothing was added.']);
        $this->assertSame(3, Transaction::count());
        $this->assertNull($this->lastChange());
    }

    public function test_an_added_line_is_money_in_for_an_income_brand(): void
    {
        $response = $this->preview([
            $this->line('2026-12-01', 15000, 'SALARY TRANSFER ACME TRADING', ['brand' => 'Salary']),
            $this->line('2026-12-06', 80, 'CORNER SHOP DXB'),
        ])->assertOk();

        HisabiServer::tool(ApplyImport::class, ['preview_id' => $this->value($response, 'preview_id')])->assertOk();

        $this->assertSame(Transaction::IN, Transaction::where('brand_id', $this->salary->id)->sole()->direction);
        $this->assertSame(Transaction::OUT, Transaction::where('brand_id', $this->cornerShop->id)->sole()->direction);
    }

    public function test_each_transaction_is_the_match_of_one_line_only(): void
    {
        // One coffee came in by SMS, the other didn't: the statement has both
        $one = $this->fromSms($this->greenBakery, 25, '2026-12-03 08:00:00');

        $this->preview([
            $this->line('2026-12-03', 25, 'GREEN BAKERY 22'),
            $this->line('2026-12-03', 25, 'GREEN BAKERY 22'),
        ])
            ->assertOk()
            ->assertStructuredContentPaths([
                'lines.0.status' => 'matched',
                'lines.0.transaction.id' => $one->id,
                'lines.1.status' => 'new',
                'lines.1.ready' => true,
                'lines.1.brand' => 'Green Bakery',
            ]);

        // Both came in by SMS: each line has its own
        $two = $this->fromSms($this->greenBakery, 25, '2026-12-03 16:00:00');

        $this->preview([
            $this->line('2026-12-03', 25, 'GREEN BAKERY 22'),
            $this->line('2026-12-03', 25, 'GREEN BAKERY 22'),
        ])
            ->assertOk()
            ->assertStructuredContentPaths([
                'counts.matched' => 2,
                'lines.0.transaction.id' => $one->id,
                'lines.1.transaction.id' => $two->id,
            ]);
    }

    public function test_a_run_of_equal_purchases_dated_a_day_late_leaves_the_last_line_unclear_not_new(): void
    {
        // Hand-added, not from SMS, so this isn't the week-long SMS lookback at work: each a day before the line that pairs with it
        $ten = $this->transaction($this->cornerShop, 15, '2026-12-10 12:00:00');
        $this->transaction($this->cornerShop, 15, '2026-12-11 12:00:00');
        $this->transaction($this->cornerShop, 15, '2026-12-12 12:00:00');
        $this->transaction($this->cornerShop, 15, '2026-12-13 12:00:00');

        $this->preview([
            $this->line('2026-12-11', 15, 'CORNER SHOP DXB'),
            $this->line('2026-12-12', 15, 'CORNER SHOP DXB'),
            $this->line('2026-12-13', 15, 'CORNER SHOP DXB'),
            // Every nearby transaction already went to an earlier line, but freeing the chain up reaches the 10th's
            $this->line('2026-12-14', 15, 'CORNER SHOP DXB'),
        ])
            ->assertOk()
            ->assertStructuredContentPaths([
                'counts.matched' => 3,
                'counts.new' => 0,
                'counts.unclear' => 1,
                'lines.3.status' => 'unclear',
                'lines.3.candidates.0.id' => $ten->id,
            ]);

        $this->assertSame(4, Transaction::count());
    }

    public function test_a_free_transaction_more_than_a_week_back_still_leaves_a_line_unclear_not_new(): void
    {
        // A run of ten days: far enough that the week-long SMS lookback alone can't reach the free, 10th one
        $ten = $this->fromSms($this->cornerShop, 15, '2026-12-10 12:00:00');
        foreach (range(11, 19) as $day) {
            $this->fromSms($this->cornerShop, 15, "2026-12-{$day} 12:00:00");
        }

        $this->preview(collect(range(11, 20))->map(fn (int $day) => $this->line("2026-12-{$day}", 15, 'CORNER SHOP DXB'))->all())
            ->assertOk()
            ->assertStructuredContentPaths([
                'counts.matched' => 9,
                'counts.new' => 0,
                'counts.unclear' => 1,
                'lines.9.status' => 'unclear',
                'lines.9.candidates.0.id' => $ten->id,
            ]);
    }

    public function test_a_line_at_a_known_brand_is_never_matched_to_another_brands_sms(): void
    {
        Brand::factory()->create(['name' => 'Sunrise Fuel', 'category_id' => $this->groceries->id]);
        // Another card's SMS: the same amount and day, but at a different brand
        $other = $this->fromSms($this->cornerShop, 100, '2026-12-05 09:00:00');

        $this->preview([$this->line('2026-12-05', 100, 'SUNRISE FUEL 1234 DXB')])
            ->assertOk()
            ->assertStructuredContentPaths([
                'lines.0.status' => 'unclear',
                'lines.0.candidates.0.id' => $other->id,
                'lines.0.candidates.0.brand' => 'Corner Shop',
            ]);
    }

    public function test_an_sms_up_to_a_week_before_the_line_is_unclear_not_matched(): void
    {
        $sms = $this->fromSms($this->cornerShop, 120, '2026-12-03 09:00:00');

        $this->preview([$this->line('2026-12-08', 120, 'CORNER SHOP DXB')])
            ->assertOk()
            ->assertStructuredContentPaths([
                'lines.0.status' => 'unclear',
                'lines.0.candidates.0.id' => $sms->id,
            ]);
    }

    public function test_the_weeklong_sms_lookback_does_not_apply_without_an_sms(): void
    {
        // The same five-day gap, but hand-added: a statement is never this early for something not from SMS
        $this->transaction($this->cornerShop, 120, '2026-12-03 09:00:00');

        $this->preview([$this->line('2026-12-08', 120, 'CORNER SHOP DXB')])
            ->assertOk()
            ->assertStructuredContentPaths(['lines.0.status' => 'new']);
    }

    public function test_the_weeklong_sms_lookback_does_not_apply_after_the_line(): void
    {
        // An SMS after the line: a statement never predates its own SMS
        $this->fromSms($this->greenBakery, 120, '2026-12-06 09:00:00');

        $this->preview([$this->line('2026-12-01', 120, 'GREEN BAKERY 22')])
            ->assertOk()
            ->assertStructuredContentPaths(['lines.0.status' => 'new']);
    }

    public function test_a_new_line_finds_its_brand_through_an_alias_in_its_text(): void
    {
        Brand::factory()->create(['name' => 'Sunny Pharmacy', 'category_id' => $this->groceries->id, 'aliases' => ['SUNNY * PHY']]);

        $this->preview([
            $this->line('2026-12-11', 64.75, 'POS 1485 SUNNY 138 PHY DUBAI'),
            $this->line('2026-12-12', 19, 'POS 7781 QWXZ TRADING'),
        ])
            ->assertOk()
            ->assertStructuredContentPaths([
                'lines.0.status' => 'new',
                'lines.0.ready' => true,
                'lines.0.brand' => 'Sunny Pharmacy',
                'lines.0.new_brand' => false,
                // Statement text never makes a brand: it needs one from the app
                'lines.1.status' => 'new',
                'lines.1.ready' => false,
                'lines.1.problem' => 'No brand: none was given, and its text matches none of Hisabi\'s brands. Give its brand (the merchant in plain words) and preview it again.',
                'ready_to_add' => 1,
            ]);
    }

    public function test_an_unsafe_new_brand_name_is_flagged_in_the_preview_and_never_added(): void
    {
        Brand::factory()->create(['name' => 'SPAR EXPRESS MARINA']);

        $response = $this->preview([
            $this->line('2026-12-11', 20, 'SPA DAY CENTRE', ['brand' => 'Spa']),
            $this->line('2026-12-11', 21, 'DU BILL PAYMENT', ['brand' => 'du']),
            $this->line('2026-12-11', 22, 'CORNER SHOP', ['brand' => 'Corner * Shop']),
            $this->line('2026-12-11', 23, 'SUNRISE FLORIST', ['brand' => 'Sunrise Florist']),
        ])
            ->assertOk()
            ->assertStructuredContentPaths([
                'lines.0.ready' => false,
                'lines.1.ready' => false,
                'lines.2.ready' => false,
                'lines.3.ready' => true,
                'ready_to_add' => 1,
            ])
            ->assertStructuredContentPath('lines.0.problem', fn (string $problem) => str_contains($problem, 'Did you mean SPAR EXPRESS MARINA?'))
            ->assertStructuredContentPath('lines.1.problem', fn (string $problem) => str_contains($problem, 'too short'))
            ->assertStructuredContentPath('lines.2.problem', fn (string $problem) => str_contains($problem, 'can\'t contain "*"'));

        HisabiServer::tool(ApplyImport::class, ['preview_id' => $this->value($response, 'preview_id')])
            ->assertOk()
            ->assertStructuredContentPaths([
                'added.0.index' => 3,
                'added.0.transaction.brand' => 'Sunrise Florist',
                'skipped.0.index' => 0,
                'skipped.1.index' => 1,
                'skipped.2.index' => 2,
            ])
            ->assertStructuredContentPath('skipped.0.reason', fn (string $reason) => str_contains($reason, 'Did you mean SPAR EXPRESS MARINA?'));

        $this->assertSame(1, Transaction::count());
        $this->assertSame(0, Brand::query()->whereIn('name', ['Spa', 'du', 'Corner * Shop'])->count());

        // Asked for by index, it's still refused, with the reason
        $response = $this->preview([$this->line('2026-12-12', 20, 'SPA DAY CENTRE', ['brand' => 'Spa'])]);
        HisabiServer::tool(ApplyImport::class, ['preview_id' => $this->value($response, 'preview_id'), 'lines' => [0]])
            ->assertOk()
            ->assertStructuredContentPaths(['added' => [], 'skipped.0.index' => 0])
            ->assertStructuredContentPath('skipped.0.reason', fn (string $reason) => str_contains($reason, 'Did you mean SPAR EXPRESS MARINA?'));
        $this->assertSame(1, Transaction::count());
    }

    public function test_apply_adds_only_the_new_lines_that_are_ready_and_undo_takes_them_away_with_their_new_brands(): void
    {
        $shop = $this->fromSms($this->cornerShop, 45, '2026-12-03 18:42:05');
        $this->fromSms($this->greenBakery, 9, '2026-12-04 08:00:00');
        $this->fromSms($this->greenBakery, 9, '2026-12-04 09:00:00');
        $before = $this->snapshot();

        $previewId = $this->value($this->preview([
            $this->line('2026-12-03', 45, 'POS CORNER SHOP DXB'),
            $this->line('2026-12-04', 9, 'GREEN BAKERY 22'),
            $this->line('2026-12-06', 80.4, 'CORNER SHOP DXB', ['note' => 'Weekly shop']),
            $this->line('2026-12-07', 230, 'SUNRISE FLORIST LLC', ['brand' => 'Sunrise Florist']),
            $this->line('2026-12-09', 40, 'SUNRISE FLORIST 2', ['brand' => 'Sunrise Florist']),
            $this->line('2026-12-10', 19, 'POS 7781 QWXZ TRADING'),
        ])->assertOk()->assertStructuredContentPaths([
            'counts.matched' => 1,
            'counts.unclear' => 1,
            'counts.new' => 4,
            'ready_to_add' => 3,
            'lines.4.brand' => 'Sunrise Florist',
            'lines.4.new_brand' => true,
        ]), 'preview_id');

        $response = HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])
            ->assertOk()
            ->assertStructuredContentPaths([
                'added.0.index' => 2,
                'added.0.transaction.date' => '2026-12-06',
                'added.0.transaction.amount' => 80.4,
                'added.0.transaction.brand' => 'Corner Shop',
                'added.0.transaction.category' => 'Groceries',
                'added.0.transaction.note' => 'Weekly shop',
                'added.1.index' => 3,
                'added.1.transaction.brand' => 'Sunrise Florist',
                'added.1.transaction.category' => null,
                'added.2.index' => 4,
                'added.2.transaction.brand' => 'Sunrise Florist',
                'skipped.0.index' => 5,
                'change.summary' => 'Imported 3 transactions from a statement',
                'currency' => 'AED',
            ])
            ->assertStructuredContentPath('new_brands', fn (array $notes) => count($notes) === 1 && str_starts_with($notes[0], 'Sunrise Florist is a new brand'))
            ->assertStructuredContentPath('skipped.0.reason', fn (string $reason) => str_starts_with($reason, 'No brand'));

        $this->assertSame(6, Transaction::count());
        $florist = Brand::query()->where('name', 'Sunrise Florist')->sole();
        $this->assertNull($florist->category_id);
        $this->assertSame(2, $florist->transactions()->count());
        $added = Transaction::query()->where('amount', 80.4)->sole();
        $this->assertSame('2026-12-06 00:00:00', $added->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('Weekly shop', $added->note);
        // The matched transaction is left as it was
        $this->assertSame('2026-12-03 18:42:05', $shop->fresh()->created_at->format('Y-m-d H:i:s'));

        $change = $this->lastChange();
        $this->assertSame('Imported 3 transactions from a statement', $change->description);
        $this->assertSame('Claude', $change->getProperty('app'));

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])
            ->assertOk()
            ->assertStructuredContentPath('undone.summary', 'Imported 3 transactions from a statement');

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_apply_adds_only_the_lines_asked_for_and_refuses_one_that_was_not_new(): void
    {
        $this->fromSms($this->cornerShop, 45, '2026-12-03 18:42:05');

        $previewId = $this->value($this->preview([
            $this->line('2026-12-03', 45, 'CORNER SHOP DXB'),
            $this->line('2026-12-06', 80, 'CORNER SHOP DXB'),
            $this->line('2026-12-07', 12, 'GREEN BAKERY 22'),
        ]), 'preview_id');

        // A matched line, or one the preview doesn't have, is refused, and the preview still works
        HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId, 'lines' => [0, 2]])
            ->assertHasErrors(['Line 0 was matched in the preview, and matched and unclear lines are never added.']);
        HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId, 'lines' => [7]])
            ->assertHasErrors(['That preview has no line 7; its lines are 0 to 2.']);
        HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId, 'lines' => []])
            ->assertHasErrors(['Give the indexes of the new lines to add as a list']);
        $this->assertSame(1, Transaction::count());

        HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId, 'lines' => [2]])
            ->assertOk()
            ->assertStructuredContentPaths([
                'added.0.index' => 2,
                'added.0.transaction.brand' => 'Green Bakery',
                'change.summary' => 'Imported 1 transaction from a statement',
            ])
            ->assertStructuredContentPath('skipped', null);

        $this->assertSame(2, Transaction::count());
    }

    public function test_apply_matches_again_and_skips_a_line_an_sms_matched_since_the_preview(): void
    {
        $previewId = $this->value($this->preview([
            $this->line('2026-12-03', 45, 'CORNER SHOP DXB'),
            $this->line('2026-12-06', 80, 'CORNER SHOP DXB'),
        ])->assertOk()->assertStructuredContentPath('counts.new', 2), 'preview_id');

        // The SMS for the first line syncs while the person looks at the preview
        $synced = $this->fromSms($this->cornerShop, 45, '2026-12-03 18:42:05');

        HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])
            ->assertOk()
            ->assertStructuredContentPaths([
                'added.0.index' => 1,
                'skipped.0.index' => 0,
                'change.summary' => 'Imported 1 transaction from a statement',
            ])
            ->assertStructuredContentPath('skipped.0.reason', fn (string $reason) => str_starts_with($reason, "Matched since the preview: transaction {$synced->id} (45.00 at Corner Shop on 2026-12-03)"));

        $this->assertSame(2, Transaction::count());
        $this->assertSame(1, Transaction::query()->where('amount', 45)->count());
    }

    public function test_the_preview_id_is_single_use_bound_to_its_app_and_expires(): void
    {
        $previewId = $this->value($this->preview([$this->line('2026-12-06', 80, 'CORNER SHOP DXB')]), 'preview_id');

        // Another app can't use it, and trying doesn't use it up
        $this->connect('ChatGPT');
        HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])->assertHasErrors(['That preview_id is unknown']);
        $this->assertSame(0, Transaction::count());

        $this->actAs($this->claude);
        HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])->assertOk();
        HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])->assertHasErrors(['That preview_id is unknown, has expired (previews last 30 minutes), or was applied already.']);
        $this->assertSame(1, Transaction::count());

        $previewId = $this->value($this->preview([$this->line('2026-12-07', 12, 'GREEN BAKERY 22')]), 'preview_id');
        $this->travel(31)->minutes();

        HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])->assertHasErrors(['has expired']);
        HisabiServer::tool(ApplyImport::class, ['preview_id' => 'not-an-id'])->assertHasErrors(['That preview_id is unknown']);
        HisabiServer::tool(ApplyImport::class, [])->assertHasErrors(['Give the preview_id']);
        $this->assertSame(1, Transaction::count());
    }

    public function test_the_preview_refuses_lines_it_cannot_read(): void
    {
        foreach ([
            [[], 'Give the statement\'s lines as a list'],
            [[$this->line('2026-12-03', 0, 'CORNER SHOP')], 'Line 0: the amount is a positive number'],
            [[$this->line('2026-12-03', 10, 'CORNER SHOP'), $this->line('2026-12-03', -10, 'REFUND')], 'Line 1: the amount is a positive number'],
            [[$this->line('2026/12/03', 10, 'CORNER SHOP')], 'Line 0: dates must be YYYY-MM-DD'],
            [[['date' => '2026-12-03', 'amount' => 10]], 'Line 0 has no description'],
            [[$this->line('2026-12-03', 10, 'CORNER SHOP'), $this->line('2026-12-22', 10, 'CORNER SHOP')], 'Line 1: 2026-12-22 is in the future.'],
            [array_fill(0, 501, $this->line('2026-12-03', 10, 'CORNER SHOP')), 'At most 500 lines at a time'],
        ] as [$lines, $error]) {
            HisabiServer::tool(PreviewImport::class, ['lines' => $lines])->assertHasErrors([$error]);
        }
    }

    public function test_matching_500_lines_takes_no_more_queries_than_matching_5(): void
    {
        $brands = collect(range(1, 40))->map(fn (int $i) => Brand::factory()->create([
            'name' => "Test Merchant {$i}",
            'category_id' => $this->groceries->id,
            'aliases' => ["TMERCH {$i} *"],
        ]));

        foreach (range(0, 299) as $i) {
            $transaction = $this->transaction($brands[$i % 40], 10 + $i, Carbon::parse('2026-10-01')->addDays($i % 75)->format('Y-m-d') . ' 12:00:00');

            if ($i % 2 === 0) {
                Sms::factory()->create(['body' => "Purchase of AED {$transaction->amount}", 'transaction_id' => $transaction->id]);
            }
        }

        $lines = collect(range(0, 499))->map(fn (int $i) => $this->line(
            Carbon::parse('2026-10-01')->addDays($i % 75)->format('Y-m-d'),
            10 + ($i % 320),
            'POS TMERCH ' . (($i % 45) + 1) . ' DUBAI',
            $i % 7 === 0 ? ['brand' => 'Fresh Mart ' . $i] : [],
        ))->all();

        $few = $this->queriesFor(array_slice($lines, 0, 5));
        $many = $this->queriesFor($lines);

        $this->assertSame($few, $many);
        $this->assertLessThanOrEqual(6, $many);
    }

    public function test_a_connection_that_may_only_see_has_no_import_tools(): void
    {
        $this->actAs($this->claude, ['mcp:read']);

        HisabiServer::tool(PreviewImport::class, ['lines' => [$this->line('2026-12-06', 80, 'CORNER SHOP DXB')]])->assertNotRegistered();
        HisabiServer::tool(ApplyImport::class, ['preview_id' => (string) Str::uuid()])->assertNotRegistered();

        $this->assertSame(0, Transaction::count());
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function preview(array $lines): TestResponse
    {
        return HisabiServer::tool(PreviewImport::class, ['lines' => $lines]);
    }

    /**
     * @return array<string, mixed>
     */
    private function line(string $date, float $amount, string $description, array $extra = []): array
    {
        return ['date' => $date, 'amount' => $amount, 'description' => $description, ...$extra];
    }

    // How many queries one preview of $lines runs, the brand list read afresh as in a new request
    private function queriesFor(array $lines): int
    {
        app(BrandMatcher::class)->forget();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->preview($lines)->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    // A transaction read from an SMS, the way a synced or pasted message leaves it
    private function fromSms(Brand $brand, float $amount, string $at): Transaction
    {
        $transaction = $this->transaction($brand, $amount, $at);
        Sms::factory()->create(['body' => "Purchase of AED {$amount} at " . Str::upper($brand->name), 'transaction_id' => $transaction->id]);

        return $transaction;
    }

    private function transaction(Brand $brand, float $amount, string $at): Transaction
    {
        return Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => $amount, 'created_at' => $at, 'note' => null]);
    }
}
