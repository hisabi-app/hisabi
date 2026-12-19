<?php

namespace Tests\Unit\Models;

use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Category\Models\Category;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MassAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public static function refusedAttributes(): array
    {
        return [
            'transaction id' => [Transaction::class, 'id'],
            'transaction updated_at' => [Transaction::class, 'updated_at'],
            'brand id' => [Brand::class, 'id'],
            'category id' => [Category::class, 'id'],
            'sms id' => [Sms::class, 'id'],
            'sms fingerprint' => [Sms::class, 'fingerprint'],
            'budget id' => [Budget::class, 'id'],
        ];
    }

    #[DataProvider('refusedAttributes')]
    public function test_a_column_outside_fillable_is_refused(string $model, string $attribute)
    {
        $this->expectException(MassAssignmentException::class);

        (new $model())->fill([$attribute => 99]);
    }

    public function test_every_column_the_app_writes_is_fillable()
    {
        $category = Category::create(['name' => 'Groceries', 'type' => Category::EXPENSES, 'color' => 'green', 'icon' => 'cart']);
        $brand = Brand::create(['name' => 'Corner Market', 'category_id' => $category->id, 'aliases' => ['CORNER MKT']]);
        $transaction = Transaction::create(['amount' => 12.5, 'brand_id' => $brand->id, 'note' => 'Milk', 'created_at' => '2026-03-04 10:00:00']);
        $sms = Sms::create([
            'body' => 'Purchase of AED 12.50 at CORNER MKT',
            'meta' => ['data' => ['amount' => '12.50']],
            'transaction_id' => $transaction->id,
            'external_id' => 'guid-1',
            'sender' => 'BANK',
            'received_at' => '2026-03-04 10:00:00',
        ]);
        $budget = Budget::create([
            'name' => 'Food',
            'amount' => 500,
            'reoccurrence' => Budget::MONTHLY,
            'period' => 1,
            'saving' => false,
            'start_at' => '2026-03-01',
            'end_at' => null,
        ]);

        $this->assertSame('cart', $category->fresh()->icon);
        $this->assertSame(['CORNER MKT'], $brand->fresh()->aliases);
        $this->assertSame('2026-03-04 10:00:00', $transaction->fresh()->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('guid-1', $sms->fresh()->external_id);
        $this->assertNotNull($sms->fresh()->fingerprint);
        $this->assertSame(Budget::MONTHLY, $budget->fresh()->reoccurrence);
    }
}
