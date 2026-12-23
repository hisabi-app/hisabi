<?php

namespace Tests\Feature\Accounts;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Account\Services\AccountService;
use App\Domains\Account\Services\BalanceReader;
use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Home\Services\HomeService;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Domains\Transfer\Services\TransferService;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Other assets: money that's yours but isn't cash or an investment (school fees paid ahead, a deposit, money lent).
 * One counts in net worth and nowhere else: not in cash, savings or investments, money moved into it is never "saved",
 * and its checks are valuations, never compared with its transactions. Invented accounts and amounts.
 */
class OtherAssetsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 12:00:00');
        config(['hisabi.currency' => 'AED']);

        $this->user = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_an_other_asset_counts_in_net_worth_and_not_in_cash_savings_or_investments(): void
    {
        $this->typed(Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]), 4000, '2026-12-01 23:59:59');
        $this->typed(Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS]), 2000, '2026-12-01 23:59:59');
        $this->typed(Account::factory()->create(['name' => 'Index fund', 'kind' => Account::INVESTMENT]), 3000, '2026-12-01 23:59:59');
        $this->typed(Account::factory()->create(['name' => 'School fees paid ahead', 'kind' => Account::OTHER]), 12000, '2026-12-01 23:59:59');
        $ledger = app(Ledger::class);
        $lookup = app(LookupService::class);

        // 4,000 + 2,000 + 3,000, and the 12,000 paid ahead
        $this->assertSame(21000.0, $ledger->netWorth());
        $this->assertSame([21000.0], $ledger->accountTotals('net_worth', [null]));
        $this->assertSame(4000.0, $ledger->cash());
        $this->assertSame(2000.0, $ledger->accountTotal('savings'));
        $this->assertSame(3000.0, $ledger->accountTotal('investment'));
        $this->assertSame([4000.0], $ledger->accountTotals('cash', [null]));

        // Ask (the kiosk and AI apps) reads the same
        $this->assertSame(21000.0, $lookup->balance('net_worth')['total']);
        $this->assertSame(4000.0, $lookup->balance('cash')['total']);
        $this->assertSame(2000.0, $lookup->balance('savings')['total']);
        $this->assertSame(3000.0, $lookup->balance('investment')['total']);

        $this->actingAs($this->user)->getJson('/api/v1/metrics/net-worth')->assertJsonPath('data.value', 21000);
        $this->getJson('/api/v1/accounts')->assertJsonPath('net_worth', 21000);
    }

    public function test_money_moved_into_an_other_asset_is_never_saved(): void
    {
        $everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]);
        $visa = Account::factory()->create(['name' => 'Visa', 'kind' => Account::CREDIT_CARD]);
        $rainy = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS]);
        $fees = Account::factory()->create(['name' => 'School fees paid ahead', 'kind' => Account::OTHER]);
        $transfers = app(TransferService::class);
        $pay = Brand::factory()->create(['category_id' => Category::factory()->create(['type' => Category::INCOME])->id]);
        $school = Brand::factory()->create(['name' => 'Example School', 'category_id' => Category::factory()->create(['name' => 'Education', 'type' => Category::EXPENSES])->id]);

        // Months of history, so the home shows insights
        Transaction::query()->create(['amount' => 10000, 'brand_id' => $pay->id, 'created_at' => '2026-09-01 09:00:00', 'account_id' => $everyday->id, 'direction' => Transaction::IN]);
        Transaction::query()->create(['amount' => 10000, 'brand_id' => $pay->id, 'created_at' => '2026-12-01 09:00:00', 'account_id' => $everyday->id, 'direction' => Transaction::IN]);
        // The card pays the school year into the account; this month's installment is spending from it
        $transfers->create($visa->id, $fees->id, 9000, null, '2026-12-02 09:00:00');
        Transaction::query()->create(['amount' => 750, 'brand_id' => $school->id, 'created_at' => '2026-12-05 09:00:00', 'account_id' => $fees->id, 'direction' => Transaction::OUT]);
        // From Everyday too, after the one move into savings, so it would be the last saving if it counted
        $transfers->create($everyday->id, $rainy->id, 500, null, '2026-12-03 09:00:00');
        $transfers->create($everyday->id, $fees->id, 1200, null, '2026-12-08 09:00:00');
        $ledger = app(Ledger::class);
        $month = [Carbon::parse('2026-12-01'), Carbon::parse('2026-12-20 23:59:59')];

        // Only the 500 into Rainy day is put aside; nothing moved into investments
        $this->assertSame([Account::SAVINGS => 500.0, Account::INVESTMENT => 0.0], $ledger->movedInto([Account::SAVINGS, Account::INVESTMENT], $month));
        $this->assertSame(500.0, $ledger->putAside(Category::SAVINGS, $month));
        $this->assertSame(0.0, $ledger->putAside(Category::INVESTMENT, $month));
        $this->assertSame(['at' => '2026-12-03 09:00:00', 'account' => ['id' => $rainy->id, 'name' => 'Rainy day']], $ledger->lastMovedInto(Account::SAVINGS, $month));

        // The income split: the installment is spending, the year paid ahead isn't saved or invested
        $this->actingAs($this->user)
            ->getJson('/api/v1/metrics/income-allocation?from=2026-12-01&to=2026-12-20')
            ->assertOk()
            ->assertJsonPath('data.income', 10000)
            ->assertJsonPath('data.spent', 750)
            ->assertJsonPath('data.saved', 500)
            ->assertJsonPath('data.invested', 0);

        // The home's "You saved"
        $saved = collect($this->getJson('/api/v1/home')->assertOk()->json('data.insights'))->keyBy('kind')['saved'];
        $this->assertEquals(500, $saved['total']);
        $this->assertSame('2026-12-03', $saved['last_at']);
        $this->assertSame(['id' => $rainy->id, 'name' => 'Rainy day'], $saved['account']);

        // Ask's savings and investment totals
        $lookup = app(LookupService::class);
        $this->assertSame(500.0, $lookup->total($month[0], $month[1], 'savings')['total']);
        $this->assertSame(0.0, $lookup->total($month[0], $month[1], 'investment')['total']);

        // It still holds what came in less what went out: 9,000 + 1,200 − 750
        $this->assertSame(9450.0, app(AccountService::class)->find($fees->id)->shown());
    }

    public function test_its_checks_are_valuations_never_compared_with_its_transactions(): void
    {
        $deposit = Account::factory()->create(['name' => 'Rent deposit', 'kind' => Account::OTHER]);
        $everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]);

        // The same history on both: a check, 1,000 out, and a check 500 below what the transactions leave
        foreach ([$deposit, $everyday] as $account) {
            $this->typed($account, 12000, '2026-12-01 23:59:59');
            Transaction::factory()->create(['account_id' => $account->id, 'direction' => Transaction::OUT, 'amount' => 1000, 'created_at' => '2026-12-05 10:00:00']);
            $this->typed($account, 10500, '2026-12-10 23:59:59');
        }

        $deposit = $deposit->fresh();
        $this->assertTrue($deposit->isValuedByHand());
        $this->assertFalse($deposit->isCompared());
        $this->assertFalse($deposit->isDebt());

        // Everyday is off by 500; the deposit's later check is simply its value now
        $gaps = app(Ledger::class)->gaps([$deposit, $everyday->fresh()], Carbon::parse('2026-11-01'));
        $this->assertSame([$everyday->id], array_keys($gaps));
        $this->assertSame(['off', -500.0], [$gaps[$everyday->id][1]['state'], $gaps[$everyday->id][1]['difference']]);

        $this->actingAs($this->user)->getJson("/api/v1/accounts/{$deposit->id}")
            ->assertOk()
            ->assertJsonPath('status.state', 'none')
            ->assertJsonPath('account.shown', 10500)
            ->assertJsonPath('account.valued_by_hand', true)
            ->assertJsonPath('account.is_debt', false);
        $offBy = app(HomeService::class)->getNeedsYou(collect())['off_by'];
        $this->assertSame([$everyday->id], array_column(array_column($offBy['items'], 'account'), 'id'));
    }

    public function test_the_accounts_page_lists_other_assets_after_property_and_before_loans(): void
    {
        $this->typed(Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]), 4000, '2026-12-01 23:59:59');
        $this->typed(Account::factory()->create(['name' => 'Home', 'kind' => Account::PROPERTY]), 900000, '2026-12-01 23:59:59');
        $this->typed(Account::factory()->create(['name' => 'Home loan', 'kind' => Account::LOAN]), 600000, '2026-12-01 23:59:59');
        $this->typed(Account::factory()->create(['name' => 'School fees paid ahead', 'kind' => Account::OTHER]), 12000, '2026-12-01 23:59:59');

        $this->actingAs($this->user)
            ->postJson('/api/v1/accounts', ['name' => 'Rent deposit', 'kind' => 'other', 'balance' => 5000, 'on' => '2026-12-01'])
            ->assertCreated()
            ->assertJsonPath('account.kind', 'other')
            ->assertJsonPath('account.group', 'other')
            ->assertJsonPath('account.is_debt', false)
            ->assertJsonPath('account.valued_by_hand', true)
            ->assertJsonPath('account.shown', 5000);

        $this->getJson('/api/v1/accounts')
            ->assertOk()
            ->assertJsonPath('groups.*.key', ['cash', 'property', 'other', 'loans'])
            ->assertJsonPath('groups.2.label', 'Other assets')
            ->assertJsonPath('groups.2.total', 17000)
            ->assertJsonPath('groups.2.accounts.*.name', ['School fees paid ahead', 'Rent deposit'])
            ->assertJsonPath('net_worth', 4000 + 900000 + 17000 - 600000);

        // The sidebar's accounts, in the same order
        $this->assertSame(
            [['Everyday', 'cash'], ['Home', 'property'], ['School fees paid ahead', 'other'], ['Rent deposit', 'other'], ['Home loan', 'loans']],
            array_map(fn (array $account) => [$account['name'], $account['group']], app(AccountService::class)->navigation())
        );

        // A kind that isn't one is still refused
        $this->postJson('/api/v1/accounts', ['name' => 'Gold coins', 'kind' => 'others'])->assertUnprocessable()->assertJsonValidationErrors(['kind']);
    }

    public function test_an_account_becomes_an_other_asset_keeping_its_own_checks_and_dropping_a_banks_sms_balance(): void
    {
        // Kept as property until now: its typed valuation stays
        $fees = Account::factory()->create(['name' => 'School fees paid ahead', 'kind' => Account::PROPERTY]);
        $this->typed($fees, 12000, '2026-12-01 23:59:59');

        $this->actingAs($this->user)->putJson("/api/v1/accounts/{$fees->id}", ['kind' => 'other'])
            ->assertOk()
            ->assertJsonPath('account.kind', 'other')
            ->assertJsonPath('account.group', 'other')
            ->assertJsonPath('account.shown', 12000);
        $this->assertSame(1, BalanceCheck::query()->where('account_id', $fees->id)->count());

        // A current account's balance read from a bank SMS can't be what an other asset holds (no bank writes it):
        // re-read with the new kind, the SMS check goes and the typed one stays, as for property
        $lent = Account::factory()->create(['name' => 'Lent to a friend', 'kind' => Account::CURRENT]);
        $typed = $this->typed($lent, 3000, '2026-12-01 23:59:59');
        $transaction = Transaction::factory()->create(['account_id' => $lent->id, 'direction' => Transaction::OUT, 'amount' => 100, 'created_at' => '2026-12-03 14:05:00']);
        $sms = Sms::factory()->create(['body' => 'x', 'transaction_id' => $transaction->id, 'received_at' => '2026-12-03 14:05:00']);
        $this->assertTrue(app(BalanceReader::class)->fromSms($sms, 'Avl Balance is AED 2,900.00'));

        app(AccountService::class)->update($lent->id, ['kind' => Account::OTHER]);

        $this->assertSame([$typed->id], BalanceCheck::query()->where('account_id', $lent->id)->pluck('id')->all());
        $this->assertSame(2900.0, app(AccountService::class)->find($lent->id)->shown());
    }

    private function typed(Account $account, float $balance, string $at): BalanceCheck
    {
        return BalanceCheck::create(['account_id' => $account->id, 'at' => $at, 'balance' => $balance, 'source' => BalanceCheck::TYPED]);
    }
}
