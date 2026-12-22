<?php

namespace Tests\Feature\Accounts;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Ledger balances: the latest check at or before a moment plus the flows since; with no check before it,
 * the earliest after it less the flows between; with none, the flows from 0.
 */
class AccountBalancesTest extends TestCase
{
    use RefreshDatabase;

    private Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-20 12:00:00');
        $this->ledger = app(Ledger::class);
    }

    public function test_a_check_before_plus_the_flows_since(): void
    {
        $account = Account::factory()->create();
        $this->flow($account, 'out', 30, '2026-11-30 18:00:00');
        $this->check($account, 1000, '2026-12-01 23:59:59');
        $this->flow($account, 'out', 100, '2026-12-02 10:00:00');
        $this->flow($account, 'in', 50, '2026-12-03 09:00:00');

        $this->assertSame(950.0, $this->ledger->balances()[$account->id]);
        $this->assertSame(900.0, $this->ledger->balances(Carbon::parse('2026-12-02 23:59:59'))[$account->id]);
        // At the check's own moment, the check
        $this->assertSame(1000.0, $this->ledger->balances(Carbon::parse('2026-12-01 23:59:59'))[$account->id]);
    }

    public function test_before_the_first_check_it_works_backwards_from_it(): void
    {
        $account = Account::factory()->create();
        $this->flow($account, 'out', 30, '2026-11-30 18:00:00');
        $this->flow($account, 'in', 200, '2026-12-01 08:00:00');
        $this->check($account, 1000, '2026-12-01 23:59:59');

        // Before the 30 went out and the 200 came in: 1000 + 30 − 200
        $this->assertSame(830.0, $this->ledger->balances(Carbon::parse('2026-11-30 12:00:00'))[$account->id]);
        $this->assertSame(800.0, $this->ledger->balances(Carbon::parse('2026-11-30 23:59:59'))[$account->id]);
    }

    public function test_with_no_check_it_adds_up_from_zero(): void
    {
        $account = Account::factory()->create();
        $this->flow($account, 'in', 500, '2026-12-01 10:00:00');
        $this->flow($account, 'out', 200, '2026-12-02 10:00:00');
        // A refund on an expense brand: money out of a negative amount gives money back
        $this->flow($account, 'out', -15, '2026-12-03 10:00:00');
        // Another account's money and money on no account don't count
        $this->flow(Account::factory()->create(), 'in', 999, '2026-12-01 10:00:00');
        $this->flow(null, 'in', 999, '2026-12-01 10:00:00');

        $this->assertSame(315.0, $this->ledger->balances()[$account->id]);
        $this->assertFalse($this->ledger->withBalances(Account::query()->whereKey($account->id))->first()->hasChecks());
    }

    public function test_a_debt_is_negative_in_the_ledger_and_shown_as_owed(): void
    {
        $card = Account::factory()->create(['kind' => Account::CREDIT_CARD, 'credit_limit' => 5000]);
        $this->check($card, 2000, '2026-12-01 23:59:59');
        // Spending raises what's owed, a payment lowers it
        $this->flow($card, 'out', 300, '2026-12-02 10:00:00');
        $this->flow($card, 'in', 500, '2026-12-03 10:00:00');

        $loaded = $this->ledger->withBalances(Account::query()->whereKey($card->id))->first();

        $this->assertSame(-1800.0, $loaded->balance());
        $this->assertSame(1800.0, $loaded->shown());
        $this->assertSame(3200.0, $loaded->available());
    }

    public function test_a_check_tied_to_a_transaction_sits_right_after_it_among_others_at_the_same_moment(): void
    {
        $account = Account::factory()->create();
        // Three at the same moment (an SMS without a time is stored at midnight): the order is their ids
        $first = $this->flow($account, 'out', 10, '2026-12-05 00:00:00');
        $second = $this->flow($account, 'out', 20, '2026-12-05 00:00:00');
        $this->flow($account, 'out', 40, '2026-12-05 00:00:00');
        $this->check($account, 500, '2026-12-05 00:00:00', $second);

        // After it, only the third counts
        $this->assertSame(460.0, $this->ledger->balances()[$account->id]);
        // Right after the first, before the check: back from the check through the second
        $this->assertSame(520.0, $this->ledger->balanceAt($account, '2026-12-05 00:00:00', $first->id));
        // Right after the second, its check included
        $this->assertSame(500.0, $this->ledger->balanceAt($account, '2026-12-05 00:00:00', $second->id));
        // The day before: back through all three that came before the check
        $this->assertSame(530.0, $this->ledger->balances(Carbon::parse('2026-12-04 23:59:59'))[$account->id]);
    }

    public function test_a_typed_check_sits_after_every_transaction_of_its_day(): void
    {
        $account = Account::factory()->create();
        $this->flow($account, 'out', 10, '2026-12-05 09:00:00');
        $this->check($account, 300, '2026-12-05 23:59:59');
        $this->flow($account, 'out', 25, '2026-12-05 23:59:59');

        $this->assertSame(300.0, $this->ledger->balances()[$account->id]);
        $this->assertSame(325.0, $this->ledger->balanceAt($account, '2026-12-05 09:00:00'));
    }

    public function test_the_series_agrees_with_the_balance_at_every_day_and_now(): void
    {
        $account = Account::factory()->create();
        $card = Account::factory()->create(['kind' => Account::CREDIT_CARD]);
        $this->flow($account, 'in', 1000, '2026-12-01 09:00:00');
        $tied = $this->flow($account, 'out', 120, '2026-12-02 10:00:00');
        $this->flow($account, 'out', 15, '2026-12-02 18:00:00');
        $this->check($account, 900, '2026-12-02 10:00:00', $tied);
        $this->flow($account, 'out', 40, '2026-12-04 11:00:00');
        $this->check($account, 870, '2026-12-05 23:59:59');
        $this->flow($account, 'in', 60, '2026-12-07 11:00:00');
        $this->flow($card, 'out', 75, '2026-12-03 11:00:00');
        $this->check($card, 500, '2026-12-06 23:59:59');
        $this->flow($card, 'out', 25, '2026-12-08 11:00:00');

        $days = ['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06', '2026-12-07', '2026-12-08', null];
        $series = $this->ledger->series(Account::query()->get(), $days);

        foreach ($days as $i => $day) {
            $at = $day === null ? null : Carbon::parse($day . ' 23:59:59');
            $balances = $this->ledger->balances($at);

            $this->assertSame($balances[$account->id], $series[$account->id][$i], 'Current account on ' . ($day ?? 'now'));
            $this->assertSame($balances[$card->id], $series[$card->id][$i], 'Card on ' . ($day ?? 'now'));
        }

        $this->assertSame(930.0, $series[$account->id][9]);
        $this->assertSame(-525.0, $series[$card->id][9]);
    }

    public function test_every_balance_takes_three_queries_however_many_accounts(): void
    {
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->ledger->balances();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $one = Account::factory()->create();
        $this->check($one, 100, '2026-12-01 23:59:59');
        $this->flow($one, 'in', 10, '2026-12-02 10:00:00');
        $this->assertSame(3, $count());

        foreach (range(1, 8) as $i) {
            $account = Account::factory()->create(['kind' => $i % 2 ? Account::CREDIT_CARD : Account::SAVINGS]);
            $this->check($account, 100 * $i, '2026-12-01 23:59:59');
            $this->flow($account, 'out', $i, '2026-12-02 10:00:00');
        }

        $this->assertSame(3, $count());
    }

    private function flow(?Account $account, string $direction, float $amount, string $at): Transaction
    {
        return Transaction::factory()->create([
            'account_id' => $account?->id,
            'direction' => $direction,
            'amount' => $amount,
            'created_at' => $at,
        ]);
    }

    private function check(Account $account, float $balance, string $at, ?Transaction $after = null): BalanceCheck
    {
        return BalanceCheck::create([
            'account_id' => $account->id,
            'at' => $at,
            'transaction_id' => $after?->id,
            'balance' => $balance,
            'source' => $after ? BalanceCheck::SMS : BalanceCheck::TYPED,
        ]);
    }
}
