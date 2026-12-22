<?php

namespace Tests\Feature\Currencies;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Category\Models\Category;
use App\Domains\Goal\Models\Goal;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Domains\Transaction\Services\TransactionService;
use App\Domains\Transfer\Services\TransferService;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * An install with only the main currency (every one so far): every total reads the same before and after
 * base_amount, and after the migration's backfill, as adding up the amounts did. Invented data.
 */
class MainCurrencyTotalsTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_24_000001_add_base_amount_to_transactions_table.php';

    private User $user;

    /** @var array<string, Category> */
    private array $categories = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);
        Http::preventStrayRequests();

        $this->user = User::factory()->create();
        $this->seedMainCurrencyInstall();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_every_total_is_the_same_before_and_after_the_backfill_and_adds_up_the_amounts(): void
    {
        $before = $this->figures();

        // What the totals added up before base_amount: the amounts themselves
        $sumOf = fn (string $type) => (float) DB::table('transactions')
            ->join('brands', 'brands.id', '=', 'transactions.brand_id')
            ->join('categories', 'categories.id', '=', 'brands.category_id')
            ->where('categories.type', $type)
            ->sum('transactions.amount');
        $this->assertSame($sumOf(Category::EXPENSES), $before['ledger']['spending']);
        $this->assertSame($sumOf(Category::INCOME), $before['ledger']['income']);
        $this->assertSame($sumOf(Category::SAVINGS), $before['ledger']['savings']);
        $this->assertSame(0, DB::table('transactions')->where(fn ($query) => $query->whereNull('base_amount')->orWhereColumn('base_amount', '!=', 'amount'))->count());
        // Real figures, not zeros compared with zeros
        $this->assertGreaterThan(0, $before['home']['data']['month']['spent']);
        $this->assertGreaterThan(0, $before['accounts']['net_worth']);
        $this->assertGreaterThan(0, $before['kiosk']['data']['spent']);
        $this->assertNotEmpty($before['budget_history']);

        // The migration again, from no column at all: the backfill, chunked by id, through the query builder
        $updatedAt = DB::table('transactions')->orderBy('id')->pluck('updated_at', 'id')->all();
        $migration = require database_path(self::MIGRATION);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('transactions', 'base_amount'));
        $migration->up();
        app()->forgetScopedInstances();

        $this->assertSame(0, DB::table('transactions')->where(fn ($query) => $query->whereNull('base_amount')->orWhereColumn('base_amount', '!=', 'amount'))->count());
        // The rows' own timestamps stay as they were
        $this->assertSame($updatedAt, DB::table('transactions')->orderBy('id')->pluck('updated_at', 'id')->all());

        $this->assertEquals($before, $this->figures());
    }

    /**
     * Every figure the app shows: the home, the kiosk, the accounts and net worth, budgets and their history,
     * goals, every Insights metric, Ask's lookups, and the Ledger's own totals.
     *
     * @return array<string, mixed>
     */
    private function figures(): array
    {
        $this->actingAs($this->user);
        $ledger = app(Ledger::class);
        $lookup = app(LookupService::class);
        $range = ['from' => '2026-09-01', 'to' => '2026-12-20'];
        $query = http_build_query($range);
        $categoryIds = collect($this->categories)->pluck('id')->all();
        $get = fn (string $url) => $this->getJson($url)->assertOk()->json();

        return [
            'home' => $get('/api/v1/home'),
            'kiosk' => $get('/api/v1/kiosk'),
            'accounts' => $get('/api/v1/accounts'),
            'net_worth_series' => $get('/api/v1/accounts/net-worth?period=all'),
            'budgets' => $get('/api/v1/budgets'),
            'budget_history' => $get("/api/v1/budgets/history?{$query}"),
            'goals' => $get('/api/v1/goals'),
            'metrics' => collect(['net-worth', 'net-worth-trend', 'circle-pack', 'income-allocation', 'category-breakdown', 'top-brands', 'spending-over-time'])
                ->mapWithKeys(fn (string $metric) => [$metric => [$get("/api/v1/metrics/{$metric}?{$query}"), $get("/api/v1/metrics/{$metric}")]])
                ->all(),
            'ask' => [
                'month' => $lookup->total(Carbon::parse('2026-12-01'), now(), 'expenses'),
                'income' => $lookup->total(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31 23:59:59'), 'income'),
                'trend' => $lookup->trend(Carbon::parse('2026-09-01'), now(), 'week', 'expenses'),
                'balances' => collect(array_keys(LookupService::BALANCES))->mapWithKeys(fn (string $kind) => [$kind => $lookup->balance($kind)])->all(),
                'category' => $lookup->balance('net_worth', $this->categories['savings']),
                'breakdown' => $lookup->breakdown(Carbon::parse('2026-09-01'), now(), 'category', 'expenses', null, 10)->all(),
                'brands' => $lookup->breakdown(Carbon::parse('2026-09-01'), now(), 'brand', 'expenses', null, 10)->all(),
                'largest' => $lookup->transactionList(Carbon::parse('2026-09-01'), now(), 'expenses', null, null, 'largest', 5),
            ],
            'ledger' => [
                'spending' => $ledger->spending(),
                'income' => $ledger->total(Category::INCOME),
                'savings' => $ledger->total(Category::SAVINGS),
                'investment' => $ledger->total(Category::INVESTMENT),
                'net_worth' => $ledger->netWorth(),
                'net_worth_october' => $ledger->netWorth(Carbon::parse('2026-10-31 23:59:59')),
                'cash' => $ledger->cash(),
                'by_month' => $ledger->totalsByPeriod($ledger->ofType(Category::EXPENSES), Ledger::MONTH)->all(),
                'by_category' => collect([Category::EXPENSES, Category::INCOME, Category::SAVINGS, Category::INVESTMENT])
                    ->mapWithKeys(fn (string $type) => [$type => $ledger->byCategory($type)->all()])->all(),
                'totals_by_category' => $ledger->totalsByCategory($categoryIds)->all(),
                'daily_by_category' => $ledger->dailyByCategory($categoryIds, Carbon::parse('2026-11-01'), now())->toArray(),
                'running' => $ledger->runningDaily(Carbon::parse('2026-12-01'), now()),
            ],
        ];
    }

    private function seedMainCurrencyInstall(): void
    {
        foreach ([
            'groceries' => ['Groceries', Category::EXPENSES],
            'dining' => ['Dining', Category::EXPENSES],
            'pay' => ['Pay', Category::INCOME],
            'savings' => ['Rainy day fund', Category::SAVINGS],
            'investment' => ['Stocks', Category::INVESTMENT],
        ] as $key => [$name, $type]) {
            $this->categories[$key] = Category::factory()->create(['name' => $name, 'type' => $type]);
        }

        $brand = fn (string $name, string $category) => Brand::factory()->create(['name' => $name, 'category_id' => $this->categories[$category]->id]);
        $shop = $brand('Corner Shop', 'groceries');
        $bakery = $brand('Bakery', 'groceries');
        $cafe = $brand('Cafe', 'dining');
        $employer = $brand('Acme Payroll', 'pay');
        $fund = $brand('Fund top-up', 'savings');
        $broker = $brand('Broker', 'investment');
        $unsorted = Brand::factory()->create(['name' => 'NEW MERCHANT', 'category_id' => null]);

        $everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]);
        $card = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD, 'credit_limit' => 20000]);
        $savings = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS]);
        BalanceCheck::create(['account_id' => $everyday->id, 'at' => '2026-08-31 23:59:59', 'balance' => 8200.5, 'source' => BalanceCheck::TYPED]);
        BalanceCheck::create(['account_id' => $savings->id, 'at' => '2026-08-31 23:59:59', 'balance' => 15000, 'source' => BalanceCheck::TYPED]);

        $budget = Budget::factory()->create(['name' => 'Food', 'amount' => 1500, 'reoccurrence' => Budget::MONTHLY, 'start_at' => '2026-01-01']);
        $budget->categories()->attach([$this->categories['groceries']->id, $this->categories['dining']->id]);
        $goal = Goal::factory()->create(['name' => 'Rainy day', 'amount' => 5000, 'starts_on' => '2026-09-01', 'due_on' => '2027-03-31']);
        $goal->categories()->attach($this->categories['savings']->id);

        $transactions = app(TransactionService::class);
        $transfers = app(TransferService::class);

        foreach (['2026-09', '2026-10', '2026-11', '2026-12'] as $i => $month) {
            $transactions->create(18000, $employer->id, "{$month}-01 09:00:00", accountId: $everyday->id);
            $transactions->create(312.45 + $i, $shop->id, "{$month}-03 18:42:05", accountId: $card->id);
            $transactions->create(47.355, $bakery->id, "{$month}-05", accountId: $everyday->id);
            $transactions->create(86.5, $cafe->id, "{$month}-07 20:10:00", accountId: $card->id);
            $transactions->create(25, $unsorted->id, "{$month}-08 12:00:00");
            $transactions->create(1000, $fund->id, "{$month}-02 09:30:00", accountId: $everyday->id);
            $transactions->create(750.125, $broker->id, "{$month}-09 10:00:00", note: 'Monthly');
            // A refund, stored negative in its category
            $transactions->create(12.5, $shop->id, "{$month}-10 11:00:00", accountId: $card->id, direction: Transaction::IN);
            $transfers->create($everyday->id, $card->id, 400 + $i, null, "{$month}-15 09:00:00");
            $transfers->create($everyday->id, $savings->id, 500, null, "{$month}-16 09:00:00");
        }
    }
}
