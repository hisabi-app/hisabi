<?php

namespace Tests\Feature\Accounts;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AccountsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_transactions_get_money_in_for_income_brands_and_out_for_the_rest(): void
    {
        $migration = require database_path('migrations/2026_12_22_000001_add_account_to_transactions_table.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('transactions', 'direction'));
        $this->assertFalse(Schema::hasColumn('transactions', 'account_id'));

        $income = DB::table('categories')->insertGetId(['name' => 'Salary', 'type' => 'INCOME', 'color' => 'green']);
        $expenses = DB::table('categories')->insertGetId(['name' => 'Food', 'type' => 'EXPENSES', 'color' => 'red']);
        $savings = DB::table('categories')->insertGetId(['name' => 'Savings', 'type' => 'SAVINGS', 'color' => 'blue']);
        $employer = DB::table('brands')->insertGetId(['name' => 'Employer', 'category_id' => $income]);
        $bakery = DB::table('brands')->insertGetId(['name' => 'Bakery', 'category_id' => $expenses]);
        $fund = DB::table('brands')->insertGetId(['name' => 'Fund', 'category_id' => $savings]);
        $uncategorized = DB::table('brands')->insertGetId(['name' => 'New Shop', 'category_id' => null]);

        $row = fn (?int $brandId, float $amount) => DB::table('transactions')->insertGetId([
            'amount' => $amount,
            'brand_id' => $brandId,
            'created_at' => '2026-03-01 10:00:00',
            'updated_at' => '2026-03-01 10:00:00',
        ]);
        $salary = $row($employer, 18000);
        $bread = $row($bakery, 12.5);
        // A refund on an expense brand keeps its negative amount and stays money out
        $refund = $row($bakery, -4);
        $saved = $row($fund, 500);
        $unknown = $row($uncategorized, 30);
        $noBrand = $row(null, 9);

        $migration->up();

        $directions = DB::table('transactions')->pluck('direction', 'id');
        $this->assertSame('in', $directions[$salary]);
        foreach ([$bread, $refund, $saved, $unknown, $noBrand] as $id) {
            $this->assertSame('out', $directions[$id]);
        }
        $this->assertSame(['standard'], DB::table('transactions')->distinct()->pluck('kind')->all());
        $this->assertSame([null], DB::table('transactions')->distinct()->pluck('account_id')->all());
        // The backfill leaves the rows' own timestamps alone
        $this->assertSame(['2026-03-01 10:00:00'], DB::table('transactions')->distinct()->pluck('updated_at')->all());
    }
}
