<?php

namespace Tests\Feature\AI;

use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Brand\Models\Brand;
use App\Domains\Transaction\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Settings → Changes made by AI apps: the latest changes, and undoing one.
 */
class AiChangesTest extends TestCase
{
    use RefreshDatabase;

    private ChangeLog $changes;

    protected function setUp(): void
    {
        parent::setUp();

        $this->changes = new ChangeLog;
        $this->actingAs(User::factory()->create());
    }

    public function test_it_lists_the_changes_newest_first(): void
    {
        $brand = Brand::factory()->create(['name' => 'Corner Shop']);
        $this->addTransaction($brand, 40, 'Claude');
        $this->travel(1)->minutes();
        $this->addTransaction($brand, 50, 'ChatGPT');

        $response = $this->getJson('/api/v1/ai/changes')->assertOk()->assertJsonCount(2, 'data');

        $this->assertSame(['group', 'summary', 'app', 'created_at', 'undone_at'], array_keys($response->json('data.0')));
        $response
            ->assertJsonPath('data.0.summary', 'Added 50.00 at Corner Shop')
            ->assertJsonPath('data.0.app', 'ChatGPT')
            ->assertJsonPath('data.0.created_at', now()->startOfSecond()->toIso8601String())
            ->assertJsonPath('data.0.undone_at', null)
            ->assertJsonPath('data.1.summary', 'Added 40.00 at Corner Shop')
            ->assertJsonPath('data.1.app', 'Claude');
        $this->assertTrue(Str::isUuid($response->json('data.0.group')));
    }

    public function test_it_lists_five_by_default_and_up_to_100(): void
    {
        $brand = Brand::factory()->create();
        foreach (range(1, 7) as $amount) {
            $this->addTransaction($brand, $amount * 10);
        }

        $this->getJson('/api/v1/ai/changes')->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('data.0.summary', 'Added 70.00 at ' . $brand->name);
        $this->getJson('/api/v1/ai/changes?limit=6')->assertOk()->assertJsonCount(6, 'data');
        $this->getJson('/api/v1/ai/changes?limit=100')->assertOk()->assertJsonCount(7, 'data');

        $this->getJson('/api/v1/ai/changes?limit=101')->assertUnprocessable()->assertJsonValidationErrors('limit');
        $this->getJson('/api/v1/ai/changes?limit=0')->assertUnprocessable()->assertJsonValidationErrors('limit');
        $this->getJson('/api/v1/ai/changes?limit=all')->assertUnprocessable()->assertJsonValidationErrors('limit');
    }

    public function test_an_empty_log_lists_nothing(): void
    {
        $this->getJson('/api/v1/ai/changes')->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_undo_puts_the_change_back(): void
    {
        $transaction = $this->addTransaction(Brand::factory()->create(['name' => 'Corner Shop']), 40);
        $group = $this->lastGroup();

        $response = $this->postJson("/api/v1/ai/changes/{$group}/undo")
            ->assertOk()
            ->assertJsonPath('change.group', $group)
            ->assertJsonPath('change.summary', 'Added 40.00 at Corner Shop')
            ->assertJsonPath('change.app', 'Claude');

        $this->assertNotNull($response->json('change.undone_at'));
        $this->assertNull(Transaction::find($transaction->id));
        $this->getJson('/api/v1/ai/changes')->assertJsonPath('data.0.undone_at', $response->json('change.undone_at'));
    }

    public function test_an_undo_that_would_overwrite_a_later_edit_is_refused_with_the_reason(): void
    {
        $transaction = Transaction::factory()->create(['amount' => 40]);
        $this->changes->run('Changed 40.00 to 50.00', 'Claude', function (ChangeRecorder $change) use ($transaction) {
            $before = $transaction->getAttributes();
            $transaction->update(['amount' => 50]);
            $change->updated($transaction->fresh(), $before);
        });

        // Edited in the app afterwards
        $transaction->update(['amount' => 60]);

        $this->postJson("/api/v1/ai/changes/{$this->lastGroup()}/undo")
            ->assertUnprocessable()
            ->assertExactJson(['message' => "Transaction {$transaction->id} has been changed since."]);

        $this->assertEquals(60, $transaction->fresh()->amount);
        $this->getJson('/api/v1/ai/changes')->assertJsonPath('data.0.undone_at', null);
    }

    public function test_a_change_already_undone_is_refused(): void
    {
        $this->addTransaction(Brand::factory()->create(), 40);
        $group = $this->lastGroup();
        $this->postJson("/api/v1/ai/changes/{$group}/undo")->assertOk();

        $this->postJson("/api/v1/ai/changes/{$group}/undo")
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'That change has already been undone.']);
    }

    public function test_undoing_a_change_that_isnt_in_the_log_is_a_404(): void
    {
        $this->postJson('/api/v1/ai/changes/' . Str::uuid() . '/undo')
            ->assertNotFound()
            ->assertExactJson(['message' => 'That change isn’t in the log.']);

        $this->postJson('/api/v1/ai/changes/not-a-group/undo')->assertNotFound();
    }

    private function addTransaction(Brand $brand, int $amount, string $app = 'Claude'): Transaction
    {
        return $this->changes->run(sprintf('Added %.2f at %s', $amount, $brand->name), $app, function (ChangeRecorder $change) use ($brand, $amount) {
            $transaction = Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => $amount]);
            $change->created($transaction);

            return $transaction;
        });
    }

    private function lastGroup(): string
    {
        return $this->changes->latest(1)->first()->getProperty('group');
    }
}
