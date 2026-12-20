<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\ListSms;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * list_sms: the stored messages, by default the ones Hisabi couldn't read, whole, for an app to help with.
 */
class ListSmsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Transaction $purchase;
    private Sms $code;
    private Sms $pasted;
    private Sms $read;
    private Sms $transfer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 12:00:00');

        // Reading needs only "See only"
        $this->connect('Claude', ['mcp:read']);

        $groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $cornerShop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $groceries->id]);
        $this->purchase = Transaction::factory()->create(['brand_id' => $cornerShop->id, 'amount' => 45, 'created_at' => '2026-12-03 10:15:00']);

        // Synced from a phone: received in its local time, which can be the next day where it was received
        $this->code = $this->sms('Your one-time code is 482913. Never share it.', '2026-12-04 01:30:00', '2026-12-03 21:30:00', 'TESTBANK');
        // Pasted: no sender, no time received
        $this->pasted = $this->sms("Card ending 0000 was used\nfor AED 12.00 at an unknown place", null, '2026-12-10 08:00:00');
        $this->read = $this->sms('Purchase of AED 45.00 at CORNER SHOP on 03/12/2026', '2026-12-03 10:15:00', '2026-12-03 10:16:00', 'TESTBANK', $this->purchase);
        $this->transfer = $this->sms('AED 500.00 moved between your own accounts', '2026-11-28 09:00:00', '2026-11-28 09:01:00', 'OTHERBANK');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_by_default_it_lists_the_unread_ones_newest_first_whole(): void
    {
        HisabiServer::tool(ListSms::class, [])
            ->assertOk()
            ->assertStructuredContentPaths([
                'count' => 3,
                'sms' => [
                    [
                        'id' => $this->pasted->id,
                        'received_at' => null,
                        'added_at' => '2026-12-10 08:00',
                        'sender' => null,
                        'text' => "Card ending 0000 was used\nfor AED 12.00 at an unknown place",
                        'transaction_id' => null,
                    ],
                    [
                        'id' => $this->code->id,
                        'received_at' => '2026-12-04 01:30',
                        'added_at' => '2026-12-03 21:30',
                        'sender' => 'TESTBANK',
                        'text' => 'Your one-time code is 482913. Never share it.',
                        'transaction_id' => null,
                    ],
                    [
                        'id' => $this->transfer->id,
                        'received_at' => '2026-11-28 09:00',
                        'added_at' => '2026-11-28 09:01',
                        'sender' => 'OTHERBANK',
                        'text' => 'AED 500.00 moved between your own accounts',
                        'transaction_id' => null,
                    ],
                ],
            ]);
    }

    public function test_all_lists_the_read_ones_too_with_their_transaction(): void
    {
        $sms = $this->value(HisabiServer::tool(ListSms::class, ['show' => 'all'])->assertOk(), 'sms');

        $this->assertSame([$this->pasted->id, $this->code->id, $this->read->id, $this->transfer->id], array_column($sms, 'id'));
        $this->assertSame([null, null, $this->purchase->id, null], array_column($sms, 'transaction_id'));
    }

    public function test_it_filters_by_the_day_it_was_received_or_else_added(): void
    {
        $ids = fn (array $arguments) => array_column($this->value(HisabiServer::tool(ListSms::class, $arguments)->assertOk(), 'sms'), 'id');

        // Received on the 4th where the phone was, though added late on the 3rd
        $this->assertSame([$this->code->id], $ids(['from' => '2026-12-04', 'to' => '2026-12-04']));
        $this->assertSame([], $ids(['from' => '2026-12-03', 'to' => '2026-12-03']));
        $this->assertSame([$this->read->id], $ids(['from' => '2026-12-03', 'to' => '2026-12-03', 'show' => 'all']));
        // A pasted one by the day it was added, the last day in full
        $this->assertSame([$this->pasted->id, $this->code->id], $ids(['from' => '2026-12-01']));
        $this->assertSame([$this->transfer->id], $ids(['to' => '2026-11-30']));
    }

    public function test_the_limit_lists_fewer_and_the_count_says_how_many_match(): void
    {
        HisabiServer::tool(ListSms::class, ['limit' => 2])
            ->assertOk()
            ->assertStructuredContentPath('count', 3)
            ->assertStructuredContentPath('sms', fn (array $sms) => array_column($sms, 'id') === [$this->pasted->id, $this->code->id]);

        foreach (range(1, 110) as $i) {
            $this->sms("Unknown message {$i}", null, '2026-12-15 10:00:00');
        }

        // 20 by default, 100 at most
        $this->assertCount(20, $this->value(HisabiServer::tool(ListSms::class, [])->assertOk(), 'sms'));
        $this->assertSame(113, $this->value(HisabiServer::tool(ListSms::class, [])->assertOk(), 'count'));
        $this->assertCount(100, $this->value(HisabiServer::tool(ListSms::class, ['limit' => 100])->assertOk(), 'sms'));
        HisabiServer::tool(ListSms::class, ['limit' => 101])->assertHasErrors();
        HisabiServer::tool(ListSms::class, ['limit' => 0])->assertHasErrors();
    }

    public function test_it_refuses_what_it_cant_read(): void
    {
        HisabiServer::tool(ListSms::class, ['show' => 'read'])->assertHasErrors(['Show is unread or all.']);
        HisabiServer::tool(ListSms::class, ['from' => '2026/12/01'])->assertHasErrors(['Dates must be YYYY-MM-DD']);
        HisabiServer::tool(ListSms::class, ['to' => '2026-02-30'])->assertHasErrors(['Dates must be YYYY-MM-DD']);
        HisabiServer::tool(ListSms::class, ['from' => '2026-12-10', 'to' => '2026-12-01'])->assertHasErrors(['The first day is after the last one.']);
    }

    public function test_it_reads_the_messages_without_a_query_per_message(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            HisabiServer::tool(ListSms::class, ['show' => 'all', 'limit' => 100])->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $few = $queries();

        $brand = Brand::factory()->create(['name' => 'Fresh Market', 'category_id' => null]);
        foreach (range(1, 30) as $i) {
            $transaction = Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => $i, 'created_at' => '2026-12-12 10:00:00']);
            $this->sms("Purchase of AED {$i}.00 at FRESH MARKET", '2026-12-12 10:00:00', '2026-12-12 10:01:00', 'TESTBANK', $transaction);
            $this->sms("Unknown message {$i}", null, '2026-12-13 10:00:00');
        }

        $this->assertSame($few, $queries());
    }

    public function test_it_only_reads_and_is_there_for_a_connection_that_may_only_see(): void
    {
        $before = DB::table('sms')->orderBy('id')->get()->all();

        HisabiServer::tool(ListSms::class, ['show' => 'all'])->assertOk();

        $this->assertEquals($before, DB::table('sms')->orderBy('id')->get()->all());

        $this->connect('ChatGPT', ['mcp:write']);
        HisabiServer::tool(ListSms::class, [])->assertNotRegistered();
    }

    private function sms(string $text, ?string $receivedAt, string $addedAt, ?string $sender = null, ?Transaction $transaction = null): Sms
    {
        $sms = Sms::factory()->create([
            'body' => $text,
            'sender' => $sender,
            'received_at' => $receivedAt,
            'transaction_id' => $transaction?->id,
        ]);
        // Timestamps are the model's own; set when it was added the way the database keeps it
        DB::table('sms')->where('id', $sms->id)->update(['created_at' => $addedAt, 'updated_at' => $addedAt]);

        return $sms->refresh();
    }
}
