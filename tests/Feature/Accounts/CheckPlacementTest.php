<?php

namespace Tests\Feature\Accounts;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Account\Services\BalanceReader;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Domains\Transaction\Services\TransactionService;
use App\Domains\Transfer\Services\TransferService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * THE PLACEMENT RULE: `balance_checks.at` always holds a check's place (a typed, statement or AI check, its own
 * moment; an SMS check whose transaction has a time, that transaction's created_at; one whose transaction is at
 * 00:00:00, its SMS's own time that date, else that date's end), and the order checks tied at the same place sort
 * in (SMS checks first, then by sms_id, then by id). Made-up accounts, merchants and amounts.
 */
class CheckPlacementTest extends TestCase
{
    use RefreshDatabase;

    private Account $everyday;
    private Brand $shop;
    private Brand $salary;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 18:00:00');

        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT, 'numbers' => ['4821']]);
        $this->shop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => Category::factory()->create(['type' => Category::EXPENSES])->id]);
        $this->salary = Brand::factory()->create(['name' => 'Payroll', 'category_id' => Category::factory()->create(['type' => Category::INCOME])->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_midnight_checks_transaction_with_no_time_is_placed_at_its_sms_received_time(): void
    {
        $transaction = $this->spend($this->everyday, 100, '2026-12-03 00:00:00');
        $sms = Sms::factory()->create(['body' => 'x', 'transaction_id' => $transaction->id, 'received_at' => '2026-12-03 09:05:00']);

        $this->assertTrue(app(BalanceReader::class)->fromSms($sms, 'Avl Balance is AED 900.00'));

        $this->assertSame('2026-12-03 09:05:00', BalanceCheck::sole()->at->format('Y-m-d H:i:s'));
    }

    public function test_a_midnight_check_without_a_same_day_received_time_falls_to_the_end_of_its_day(): void
    {
        $transaction = $this->spend($this->everyday, 100, '2026-12-03 00:00:00');

        // Synced late: received the next day
        $late = Sms::factory()->create(['body' => 'x', 'transaction_id' => $transaction->id, 'received_at' => '2026-12-04 09:05:00']);
        app(BalanceReader::class)->fromSms($late, 'Avl Balance is AED 900.00');
        $this->assertSame('2026-12-03 23:59:59', BalanceCheck::sole()->at->format('Y-m-d H:i:s'));

        // Pasted, so it never had a received time at all
        BalanceCheck::query()->delete();
        $pasted = Sms::factory()->create(['body' => 'x', 'transaction_id' => $transaction->id, 'received_at' => null]);
        app(BalanceReader::class)->fromSms($pasted, 'Avl Balance is AED 900.00');
        $this->assertSame('2026-12-03 23:59:59', BalanceCheck::sole()->at->format('Y-m-d H:i:s'));
    }

    // B5: a salary SMS without a time, received after a 09:12 purchase that day: the balance is the salary check's
    // own figure, and the day matches — balances() and gaps() agree, both reading the same placement
    public function test_balances_and_gaps_agree_on_the_b5_case(): void
    {
        $this->typed($this->everyday, 1000, '2026-12-01 23:59:59');
        $salary = $this->income($this->everyday, 5000, '2026-12-03 00:00:00');
        $purchase = $this->spend($this->everyday, 100, '2026-12-03 09:12:00');

        // Salary's SMS carries no time of its own and is received after the purchase that day: it falls to day's end
        $salarySms = Sms::factory()->create(['body' => 'x', 'transaction_id' => $salary->id, 'received_at' => '2026-12-03 23:50:00']);
        app(BalanceReader::class)->fromSms($salarySms, 'Your balance is AED 5900.00');
        $this->smsCheck($purchase, 900);

        $this->assertSame(5900.0, app(Ledger::class)->balances()[$this->everyday->id]);
        $this->assertSame(['matches', 0.0], [$this->days()[1]['state'], $this->days()[1]['difference']]);
    }

    // B4: a window from 4 Dec equals the full history — the base check it starts from follows the same order
    public function test_a_window_from_4_dec_equals_the_full_history(): void
    {
        $this->typed($this->everyday, 1000, '2026-12-01 23:59:59');
        $salary = $this->income($this->everyday, 5000, '2026-12-03 00:00:00');
        $purchase = $this->spend($this->everyday, 100, '2026-12-03 09:12:00');
        Sms::factory()->create(['body' => 'x', 'transaction_id' => $salary->id, 'received_at' => '2026-12-03 23:50:00']);
        app(BalanceReader::class)->fromSms(Sms::sole(), 'Your balance is AED 5900.00');
        $this->smsCheck($purchase, 900);
        $five = $this->smsCheck($this->spend($this->everyday, 50, '2026-12-05 10:00:00'), 5850);

        $chain = $this->days();
        $fromFour = app(Ledger::class)->gaps([$this->everyday], Carbon::parse('2026-12-04'))[$this->everyday->id];

        $this->assertSame(['matches', 'matches'], [$chain[1]['state'], $chain[2]['state']]);
        $this->assertCount(1, $fromFour);
        $this->assertSame(['matches', $five->id, 5850.0, null], [$fromFour[0]['state'], $fromFour[0]['check_id'], $fromFour[0]['bank'], $fromFour[0]['difference'] === 0.0 ? null : $fromFour[0]['difference']]);
        $this->assertSame($chain[2]['difference'], $fromFour[0]['difference']);
    }

    public function test_at_follows_a_date_edit(): void
    {
        $transaction = $this->spend($this->everyday, 100, '2026-12-03 10:00:00');
        $check = $this->smsCheckWithSms($transaction, 900);

        // Edit always sends a date-only value; onto a genuinely different day that drops the time to midnight
        // (it's the "same day" shortcut that keeps it) — the check follows, and since its SMS wasn't received on
        // this new day either, it falls to the end of it
        app(TransactionService::class)->update(id: $transaction->id, createdAt: '2026-12-05');

        $this->assertSame('2026-12-05 00:00:00', $transaction->fresh()->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-05 23:59:59', $check->fresh()->at->format('Y-m-d H:i:s'));
    }

    public function test_at_follows_a_date_edit_onto_midnight(): void
    {
        // Moving a timed transaction onto a bare new date keeps no time of its own (Edit sends a date only, and this
        // isn't "the same day" shortcut that keeps the old time) — it falls to midnight, so its check (received the
        // same new day) moves to its SMS's own time that date
        $transaction = $this->spend($this->everyday, 100, '2026-12-03 10:00:00');
        $sms = Sms::factory()->create(['body' => 'x', 'transaction_id' => $transaction->id, 'received_at' => '2026-12-03 10:00:00']);
        app(BalanceReader::class)->fromSms($sms, 'Avl Balance is AED 900.00');
        $check = BalanceCheck::sole();

        $transaction->update(['created_at' => '2026-12-06 00:00:00']);
        app(BalanceReader::class)->place([$transaction->id]);
        $sms->update(['received_at' => '2026-12-06 11:00:00']);
        app(BalanceReader::class)->place([$transaction->id]);

        $this->assertSame('2026-12-06 11:00:00', $check->fresh()->at->format('Y-m-d H:i:s'));
    }

    public function test_at_follows_a_transfer_edit(): void
    {
        // One-sided, to an account the owner doesn't track
        $leg = app(TransferService::class)->addLeg($this->everyday->id, Transaction::OUT, 200, '2026-12-03 10:00:00');
        app(TransferService::class)->settle($leg->id, untracked: true);
        $sms = Sms::factory()->create(['body' => 'x', 'transaction_id' => $leg->id, 'received_at' => '2026-12-03 10:00:00']);
        app(BalanceReader::class)->fromSms($sms, 'Avl Balance is AED 800.00');
        $check = BalanceCheck::sole();

        app(TransferService::class)->update(
            id: $leg->linkedTransfer()->id,
            fromAccountId: $this->everyday->id,
            toAccountId: null,
            amount: 200,
            receivedAmount: null,
            date: '2026-12-04',
            time: '11:30',
        );

        $this->assertSame('2026-12-04 11:30:00', $check->fresh()->at->format('Y-m-d H:i:s'));
    }

    public function test_reread_on_a_limit_change(): void
    {
        $card = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD, 'numbers' => ['3307'], 'credit_limit' => 10000]);
        $transaction = $this->spend($card, 100, '2026-12-03 14:05:00');
        $sms = Sms::factory()->create(['body' => 'x', 'transaction_id' => $transaction->id, 'received_at' => '2026-12-03 14:05:00']);
        app(BalanceReader::class)->fromSms($sms, 'Available Limit: AED 9,935.80');

        $this->assertSame(64.2, BalanceCheck::sole()->balance);
        $this->assertSame(['available' => 9935.8, 'limit' => 10000], BalanceCheck::sole()->meta);

        $card->update(['credit_limit' => 15000]);
        $changed = app(BalanceReader::class)->reread($card->fresh());

        $this->assertSame(1, $changed);
        $this->assertSame(5064.2, BalanceCheck::sole()->balance);
        $this->assertSame(['available' => 9935.8, 'limit' => 15000], BalanceCheck::sole()->meta);

        // The account can no longer take it (its limit was taken away): the check is dropped
        $card->update(['credit_limit' => null]);
        $this->assertSame(1, app(BalanceReader::class)->reread($card->fresh()));
        $this->assertSame(0, BalanceCheck::count());
    }

    // B7: the window, base and anchor queries (all built on balance_checks as c) bound themselves first to an
    // index range (account_id=? AND at...) instead of scanning every check the account has, however many there are
    public function test_the_window_base_and_anchor_queries_search_the_index_not_scan_the_table(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('EXPLAIN QUERY PLAN is SQLite-only');
        }

        $this->typed($this->everyday, 1000, '2026-10-01 23:59:59');
        foreach (range(1, 40) as $i) {
            $this->smsCheck($this->spend($this->everyday, 1, "2026-10-{$this->day($i)} 10:00:00"), 1000 - $i);
        }
        $this->smsCheck($this->spend($this->everyday, 1, '2026-12-05 10:00:00'), 900);

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(Ledger::class)->withBalances(Account::query()->whereKey($this->everyday->id));
        app(Ledger::class)->gaps([$this->everyday], Carbon::parse('2026-12-01'));
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $checked = 0;
        $onIndex = 0;
        foreach ($log as $entry) {
            // The window, base and anchor queries (and the follow-up read of the anchors found) are all built
            // from "balance_checks as c"
            if (! str_contains($entry['query'], 'from "balance_checks" as "c"')) {
                continue;
            }

            $plan = collect(DB::select('EXPLAIN QUERY PLAN ' . $entry['query'], $entry['bindings']))->pluck('detail');
            $checked++;

            // Never a full scan of c (balance_checks), whatever else the plan does (a joined "ct", a sub-select, …)
            $this->assertFalse($plan->contains(fn (string $line) => str_starts_with($line, 'SCAN c')), $plan->implode(' | '));

            $searches = $plan->filter(fn (string $line) => str_starts_with($line, 'SEARCH c USING INDEX balance_checks_account_id_at_index'));

            if ($searches->isNotEmpty()) {
                $onIndex++;
            }

            // B7: every one of those searches narrows by `at` too, not just `account_id` — bound first to the
            // handful of checks around one moment, never a scan of every check the account has
            $this->assertTrue($searches->every(fn (string $line) => str_contains($line, 'account_id=? AND at')), $plan->implode(' | '));
        }

        // The anchor (withBalances), the base and the window itself bind to the (account_id, at) index
        $this->assertGreaterThanOrEqual(3, $onIndex);
        $this->assertGreaterThanOrEqual($onIndex, $checked);
    }

    private function day(int $i): string
    {
        return str_pad((string) (($i % 28) + 1), 2, '0', STR_PAD_LEFT);
    }

    private function days(?Account $account = null): array
    {
        $account ??= $this->everyday;

        return app(Ledger::class)->gaps([$account], Carbon::parse('2026-11-01'))[$account->id];
    }

    private function spend(Account $account, float $amount, string $at): Transaction
    {
        return Transaction::factory()->create([
            'amount' => $amount,
            'brand_id' => $this->shop->id,
            'account_id' => $account->id,
            'direction' => Transaction::OUT,
            'created_at' => $at,
        ]);
    }

    private function income(Account $account, float $amount, string $at): Transaction
    {
        return Transaction::factory()->create([
            'amount' => $amount,
            'brand_id' => $this->salary->id,
            'account_id' => $account->id,
            'direction' => Transaction::IN,
            'created_at' => $at,
        ]);
    }

    private function typed(Account $account, float $balance, string $at): BalanceCheck
    {
        return BalanceCheck::create(['account_id' => $account->id, 'at' => $at, 'balance' => $balance, 'source' => BalanceCheck::TYPED]);
    }

    // A check read from the SMS of $transaction, placed by THE PLACEMENT RULE (no real SMS here to time a midnight one)
    private function smsCheck(Transaction $transaction, float $balance): BalanceCheck
    {
        $at = $transaction->created_at->format('H:i:s') === '00:00:00'
            ? $transaction->created_at->format('Y-m-d') . ' 23:59:59'
            : $transaction->created_at->format('Y-m-d H:i:s');

        return BalanceCheck::create([
            'account_id' => $transaction->account_id,
            'at' => $at,
            'transaction_id' => $transaction->id,
            'balance' => $balance,
            'source' => BalanceCheck::SMS,
        ]);
    }

    // A check read from a real SMS, tied to $transaction, received at its own moment
    private function smsCheckWithSms(Transaction $transaction, float $balance): BalanceCheck
    {
        $sms = Sms::factory()->create(['body' => 'x', 'transaction_id' => $transaction->id, 'received_at' => $transaction->created_at]);
        app(BalanceReader::class)->fromSms($sms, "Your balance is AED {$balance}");

        return BalanceCheck::sole();
    }
}
