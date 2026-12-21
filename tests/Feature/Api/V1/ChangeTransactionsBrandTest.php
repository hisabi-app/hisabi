<?php

namespace Tests\Feature\Api\V1;

use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChangeTransactionsBrandTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Brand $from;
    private Brand $to;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->from = Brand::factory()->create([
            'name' => 'Ride Co',
            'category_id' => Category::factory()->create(['name' => 'Transport', 'type' => Category::EXPENSES])->id,
        ]);
        $this->to = Brand::factory()->create([
            'name' => 'Ride Co Food',
            'category_id' => Category::factory()->create(['name' => 'Dining', 'type' => Category::EXPENSES, 'color' => 'orange', 'icon' => 'fork-knife'])->id,
        ]);
    }

    public function test_it_requires_authentication(): void
    {
        $transaction = Transaction::factory()->create(['brand_id' => $this->from->id]);

        $this->putJson('/api/v1/transactions/brand', ['ids' => [$transaction->id], 'brand_id' => $this->to->id])
            ->assertStatus(401);

        $this->assertSame($this->from->id, $transaction->fresh()->brand_id);
    }

    public function test_it_moves_the_chosen_transactions_and_leaves_the_rest(): void
    {
        $chosen = Transaction::factory()->count(3)->create(['brand_id' => $this->from->id, 'amount' => 42.5]);
        $other = Transaction::factory()->create(['brand_id' => $this->from->id]);

        $response = $this->actingAs($this->user)
            ->putJson('/api/v1/transactions/brand', ['ids' => $chosen->pluck('id')->all(), 'brand_id' => $this->to->id]);

        $response->assertOk()
            ->assertJsonCount(3, 'transactions')
            ->assertJsonPath('transactions.0.brand.id', $this->to->id)
            ->assertJsonPath('transactions.0.brand.name', 'Ride Co Food')
            ->assertJsonPath('transactions.0.brand.category.name', 'Dining')
            ->assertJsonPath('transactions.0.brand.category.type', Category::EXPENSES)
            ->assertJsonPath('transactions.0.amount', 42.5);

        // The list's shape: the day alone, so the page groups the row under its day again
        $this->assertSame($chosen->first()->created_at->format('Y-m-d'), $response->json('transactions.0.created_at'));

        foreach ($chosen as $transaction) {
            $this->assertSame($this->to->id, $transaction->fresh()->brand_id);
        }
        $this->assertSame($this->from->id, $other->fresh()->brand_id);
    }

    public function test_it_gives_transactions_without_a_brand_one(): void
    {
        $brandless = Transaction::factory()->create(['brand_id' => null]);

        $this->actingAs($this->user)
            ->putJson('/api/v1/transactions/brand', ['ids' => [$brandless->id], 'brand_id' => $this->to->id])
            ->assertOk()
            ->assertJsonPath('transactions.0.brand.id', $this->to->id);

        $this->assertSame($this->to->id, $brandless->fresh()->brand_id);
    }

    public function test_a_transaction_already_at_the_brand_still_counts(): void
    {
        $already = Transaction::factory()->create(['brand_id' => $this->to->id]);
        $moving = Transaction::factory()->create(['brand_id' => $this->from->id]);

        $this->actingAs($this->user)
            ->putJson('/api/v1/transactions/brand', ['ids' => [$already->id, $moving->id, $moving->id], 'brand_id' => $this->to->id])
            ->assertOk()
            ->assertJsonCount(2, 'transactions');

        $this->assertSame($this->to->id, $moving->fresh()->brand_id);
    }

    public function test_it_changes_nothing_when_one_of_them_is_gone(): void
    {
        $transaction = Transaction::factory()->create(['brand_id' => $this->from->id]);
        $gone = Transaction::factory()->create(['brand_id' => $this->from->id]);
        $gone->delete();

        $this->actingAs($this->user)
            ->putJson('/api/v1/transactions/brand', ['ids' => [$transaction->id, $gone->id], 'brand_id' => $this->to->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ids');

        $this->assertSame($this->from->id, $transaction->fresh()->brand_id);
    }

    public function test_it_refuses_a_brand_that_does_not_exist(): void
    {
        $transaction = Transaction::factory()->create(['brand_id' => $this->from->id]);

        $this->actingAs($this->user)
            ->putJson('/api/v1/transactions/brand', ['ids' => [$transaction->id], 'brand_id' => 999999])
            ->assertStatus(422)
            ->assertJsonValidationErrors('brand_id');

        $this->assertSame($this->from->id, $transaction->fresh()->brand_id);
    }

    public function test_it_needs_transactions_to_move(): void
    {
        $this->actingAs($this->user)
            ->putJson('/api/v1/transactions/brand', ['ids' => [], 'brand_id' => $this->to->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ids');

        $this->actingAs($this->user)
            ->putJson('/api/v1/transactions/brand', ['ids' => ['abc'], 'brand_id' => $this->to->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ids.0');

        $this->actingAs($this->user)
            ->putJson('/api/v1/transactions/brand', ['ids' => range(1, 1001), 'brand_id' => $this->to->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ids');
    }
}
