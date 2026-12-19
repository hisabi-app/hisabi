<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\AddTransaction;
use App\Domains\AI\Mcp\Tools\ListChanges;
use App\Domains\AI\Mcp\Tools\UndoChange;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Brand\Models\Brand;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Tests\TestCase;

/**
 * list_changes and undo_change: what AI apps changed, and taking one change back.
 */
class ChangeToolsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Client $claude;
    private Brand $cornerShop;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');

        $this->claude = $this->connect('Claude');
        $this->cornerShop = Brand::factory()->create(['name' => 'Corner Shop']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_list_changes_newest_first_with_the_app_and_when_each_was_undone(): void
    {
        $first = $this->value(HisabiServer::tool(AddTransaction::class, ['amount' => 40, 'brand' => 'Corner Shop', 'date' => '2026-12-20'])->assertOk(), 'change.group');
        $this->travel(1)->minutes();
        $this->connect('ChatGPT');
        HisabiServer::tool(AddTransaction::class, ['amount' => 50, 'brand' => 'Corner Shop', 'date' => '2026-12-20'])->assertOk();
        HisabiServer::tool(UndoChange::class, ['group' => $first])->assertOk();

        // Reading the log needs only "See only"
        $this->actAs($this->claude, ['mcp:read']);

        HisabiServer::tool(ListChanges::class, [])
            ->assertOk()
            ->assertStructuredContentCount(2, 'changes')
            ->assertStructuredContentPaths([
                'changes.0.summary' => 'Added 50.00 at Corner Shop',
                'changes.0.app' => 'ChatGPT',
                'changes.0.created_at' => now()->toIso8601String(),
                'changes.0.undone_at' => null,
                'changes.1.group' => $first,
                'changes.1.summary' => 'Added 40.00 at Corner Shop',
                'changes.1.app' => 'Claude',
                'changes.1.undone_at' => now()->toIso8601String(),
            ])
            ->assertStructuredContentPath('changes.0', fn (array $change) => array_keys($change) === ['group', 'summary', 'app', 'created_at', 'undone_at']);
    }

    public function test_list_changes_lists_ten_by_default_and_up_to_fifty(): void
    {
        $changes = app(ChangeLog::class);
        foreach (range(1, 12) as $amount) {
            $changes->run("Added {$amount}.00 at Corner Shop", 'Claude', fn (ChangeRecorder $change) => $change->created(
                Transaction::factory()->create(['brand_id' => $this->cornerShop->id, 'amount' => $amount])
            ));
        }

        HisabiServer::tool(ListChanges::class, [])->assertOk()->assertStructuredContentCount(10, 'changes')
            ->assertStructuredContentPath('changes.0.summary', 'Added 12.00 at Corner Shop');
        HisabiServer::tool(ListChanges::class, ['limit' => 50])->assertOk()->assertStructuredContentCount(12, 'changes');
        HisabiServer::tool(ListChanges::class, ['limit' => 51])->assertHasErrors(['limit']);
    }

    public function test_undo_change_refuses_a_change_it_does_not_know(): void
    {
        HisabiServer::tool(UndoChange::class, ['group' => (string) Str::uuid()])->assertHasErrors(['No change has that group id. list_changes gives the ids.']);
        HisabiServer::tool(UndoChange::class, ['group' => 'last one'])->assertHasErrors(['No change has that group id.']);
        HisabiServer::tool(UndoChange::class, [])->assertHasErrors(['Give the change\'s group id']);
    }

    public function test_undo_change_says_why_it_cannot_undo_and_changes_nothing(): void
    {
        $group = $this->value(HisabiServer::tool(AddTransaction::class, ['amount' => 40, 'brand' => 'Corner Shop', 'date' => '2026-12-20'])->assertOk(), 'change.group');
        $transaction = Transaction::sole();

        // Edited in the app afterwards
        $transaction->update(['amount' => 44]);

        HisabiServer::tool(UndoChange::class, ['group' => $group])
            ->assertHasErrors(["That change can't be undone: Transaction {$transaction->id} has been changed since."]);

        $this->assertEquals(44, $transaction->fresh()->amount);
        $this->assertNull(app(ChangeLog::class)->find($group)->getProperty('undone_at'));
    }

    public function test_a_change_is_undone_once(): void
    {
        $group = $this->value(HisabiServer::tool(AddTransaction::class, ['amount' => 40, 'brand' => 'Corner Shop', 'date' => '2026-12-20'])->assertOk(), 'change.group');

        HisabiServer::tool(UndoChange::class, ['group' => $group])
            ->assertOk()
            ->assertStructuredContentPaths(['undone.group' => $group, 'undone.undone_at' => now()->toIso8601String()]);
        HisabiServer::tool(UndoChange::class, ['group' => $group])->assertHasErrors(['That change has already been undone.']);

        $this->assertSame(0, Transaction::count());
    }
}
