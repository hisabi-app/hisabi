<?php

namespace Tests\Feature\Accounts;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Account\Services\AccountService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Home\Services\HomeService;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Gaps between what banks say an account holds and what its transactions add up to, compared at the end of each
 * day, and card payments due soon. Made-up accounts and amounts.
 */
class BalanceGapsTest extends TestCase
{
    use RefreshDatabase;

    private Account $everyday;
    private Brand $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 18:00:00');

        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]);
        $this->shop = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => Category::factory()->create(['type' => Category::EXPENSES])->id]);
        // Where it starts: 1,000 at the end of 1 Dec
        $this->typed($this->everyday, 1000, '2026-12-01 23:59:59');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_day_whose_last_check_agrees_matches(): void
    {
        $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:00'), 900);
        $this->smsCheck($this->spend($this->everyday, 50, '2026-12-03 15:00:00'), 850);
        $this->smsCheck($this->spend($this->everyday, 20, '2026-12-04 09:00:00'), 830);

        $days = $this->days();

        $this->assertSame(['2026-12-01', '2026-12-03', '2026-12-04'], array_column($days, 'day'));
        $this->assertSame([null, 'matches', 'matches'], array_column($days, 'state'));
        $this->assertSame([850.0, 850.0, 0.0], [$days[1]['bank'], $days[1]['app'], $days[1]['difference']]);
    }

    public function test_a_missing_transaction_flags_its_day_and_the_next_day_starts_from_the_bank(): void
    {
        $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:00'), 900);
        // The bank also took 23.40 that Hisabi never heard of
        $this->smsCheck($this->spend($this->everyday, 50, '2026-12-03 15:00:00'), 826.6);
        $this->smsCheck($this->spend($this->everyday, 20, '2026-12-04 09:00:00'), 806.6);

        $days = $this->days();

        $this->assertSame(['off', -23.4, 826.6, 850.0], [$days[1]['state'], $days[1]['difference'], $days[1]['bank'], $days[1]['app']]);
        $this->assertSame('matches', $days[2]['state']);
    }

    public function test_sms_of_one_day_coming_in_out_of_order_is_compared_by_its_last_check(): void
    {
        // The bank took 100, then 50; the second's SMS came first, so Hisabi has it earlier in the day. B1/B5:
        // a day's bank figure is its last check by THE PLACEMENT RULE's order, full stop — there's no "a day
        // matches when any of its checks agrees" any more, so the day shows off (recoverable with "it's right")
        $this->smsCheck($this->spend($this->everyday, 50, '2026-12-03 10:00:00'), 850);
        $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:07'), 900);

        $this->assertSame(['off', 50.0], [$this->days()[1]['state'], $this->days()[1]['difference']]);
    }

    public function test_sms_without_a_time_that_came_in_out_of_order_are_compared_in_the_order_they_came(): void
    {
        // Both at midnight (the message gives only the day): with no real SMS to time them by, both fall to the
        // end of the day and are compared in the order they came, not the bank's — so the day shows off here too
        $this->smsCheck($this->spend($this->everyday, 50, '2026-12-03 00:00:00'), 850);
        $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 00:00:00'), 900);

        $this->assertSame(['off', 50.0], [$this->days()[1]['state'], $this->days()[1]['difference']]);
    }

    public function test_money_after_the_days_last_check_counts_toward_the_next_check(): void
    {
        $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:00'), 900);
        // A card paid from the bank's app: its SMS carries no balance
        $this->spend($this->everyday, 300, '2026-12-03 20:00:00');
        $this->smsCheck($this->spend($this->everyday, 20, '2026-12-05 09:00:00'), 580);

        $this->assertSame([null, 'matches', 'matches'], array_column($this->days(), 'state'));
    }

    public function test_only_current_savings_cash_and_card_accounts_are_compared(): void
    {
        $fund = Account::factory()->create(['kind' => Account::INVESTMENT]);
        $this->typed($fund, 5000, '2026-12-01 23:59:59');
        $this->typed($fund, 5400, '2026-12-10 23:59:59');

        $this->assertSame([], app(Ledger::class)->gaps([$fund], Carbon::parse('2026-11-01')));
        $this->assertSame('none', $this->show($fund)->json('status.state'));
    }

    public function test_add_the_difference_adds_the_missing_payment_on_that_day_and_clears_the_gap(): void
    {
        $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:00'), 900);
        $check = $this->smsCheck($this->spend($this->everyday, 50, '2026-12-03 15:00:00'), 826.6);

        $response = $this->actingAs(User::factory()->create())
            ->postJson("/api/v1/balance-checks/{$check->id}/difference", ['difference' => -23.4])
            ->assertCreated()
            ->assertJsonPath('transaction.amount', 23.4)
            ->assertJsonPath('transaction.direction', 'out')
            ->assertJsonPath('transaction.brand.name', 'Unidentified Payment')
            ->assertJsonPath('transaction.account.id', $this->everyday->id)
            ->assertJsonPath('account.shown', 826.6);

        $added = Transaction::query()->findOrFail($response->json('transaction.id'));
        $this->assertSame('2026-12-03 00:00:00', $added->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('matches', $this->days()[1]['state']);

        // Nothing left to add
        $this->postJson("/api/v1/balance-checks/{$check->id}/difference", ['difference' => -23.4])->assertUnprocessable();
        $this->assertSame(1, Transaction::query()->where('brand_id', $added->brand_id)->count());
    }

    public function test_add_the_difference_adds_unidentified_income_when_the_bank_holds_more(): void
    {
        $check = $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:00'), 950);

        $this->actingAs(User::factory()->create())
            ->postJson("/api/v1/balance-checks/{$check->id}/difference", ['difference' => 50])
            ->assertCreated()
            ->assertJsonPath('transaction.amount', 50)
            ->assertJsonPath('transaction.direction', 'in')
            ->assertJsonPath('transaction.brand.name', 'Unidentified Income');

        $this->assertSame('matches', $this->days()[1]['state']);
    }

    public function test_add_the_difference_on_a_card_pays_or_charges_it_the_right_way(): void
    {
        $card = Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD, 'credit_limit' => 10000]);
        $this->typed($card, 0, '2026-12-01 23:59:59');
        // The bank says 150 owed; Hisabi has 100 spent: a charge it never heard of
        $check = $this->smsCheck($this->spend($card, 100, '2026-12-03 10:00:00'), 150);

        $this->assertSame([50.0, 'off'], [$this->days($card)[1]['difference'], $this->days($card)[1]['state']]);

        $this->actingAs(User::factory()->create())
            ->postJson("/api/v1/balance-checks/{$check->id}/difference", ['difference' => 50])
            ->assertCreated()
            ->assertJsonPath('transaction.direction', 'out')
            ->assertJsonPath('transaction.amount', 50)
            ->assertJsonPath('account.shown', 150);

        $this->assertSame('matches', $this->days($card)[1]['state']);
    }

    public function test_the_difference_is_shaped_like_any_transaction_at_its_brand(): void
    {
        // Already kept in a spending category: money in there is a refund, stored negative
        Brand::factory()->create(['name' => 'Unidentified Income', 'category_id' => Category::factory()->create(['type' => Category::EXPENSES])->id]);
        $check = $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:00'), 950);

        $this->actingAs(User::factory()->create())
            ->postJson("/api/v1/balance-checks/{$check->id}/difference", ['difference' => 50])
            ->assertCreated()
            ->assertJsonPath('transaction.amount', -50)
            ->assertJsonPath('transaction.direction', 'out');

        $this->assertSame('matches', $this->days()[1]['state']);
    }

    public function test_the_difference_for_a_check_without_a_time_still_counts_before_it(): void
    {
        $check = $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 00:00:00'), 876.6);

        $this->actingAs(User::factory()->create())->postJson("/api/v1/balance-checks/{$check->id}/difference", ['difference' => -23.4])->assertCreated();

        $this->assertSame('matches', $this->days()[1]['state']);
    }

    public function test_its_right_marks_the_check_and_lets_the_gap_be(): void
    {
        $check = $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:00'), 876.6);
        $this->smsCheck($this->spend($this->everyday, 20, '2026-12-04 09:00:00'), 856.6);

        $this->actingAs(User::factory()->create())
            ->postJson("/api/v1/balance-checks/{$check->id}/accept")
            ->assertOk()
            ->assertJsonPath('account.id', $this->everyday->id)
            ->assertJsonPath('account.shown', 856.6);

        $this->assertNotNull($check->fresh()->accepted_at);
        $this->assertSame([null, 'accepted', 'matches'], array_column($this->days(), 'state'));
        $this->assertSame(0, $this->needsYou()['off_by']['count']);
        $this->show($this->everyday)->assertJsonPath('status.state', 'matches')->assertJsonPath('status.day', '2026-12-04');

        $this->postJson('/api/v1/balance-checks/999/accept')->assertNotFound();
        $this->postJson('/api/v1/balance-checks/999/difference', ['difference' => 0])->assertNotFound();
    }

    public function test_the_account_page_says_whether_it_matches_the_bank(): void
    {
        $this->show($this->everyday)->assertJsonPath('status', ['state' => 'matches', 'day' => '2026-12-01', 'difference' => null, 'check_id' => null])->assertJsonPath('due', null);

        $off = $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:00'), 876.6);
        $this->smsCheck($this->spend($this->everyday, 20, '2026-12-04 09:00:00'), 856.6);

        // Off since the day of its latest gap, though the days after it agree
        $this->show($this->everyday)->assertJsonPath('status', ['state' => 'off', 'day' => '2026-12-03', 'difference' => -23.4, 'check_id' => $off->id]);

        $empty = Account::factory()->create(['kind' => Account::SAVINGS]);
        $this->show($empty)->assertJsonPath('status', ['state' => 'none', 'day' => null, 'difference' => null, 'check_id' => null]);
    }

    public function test_gaps_older_than_60_days_are_not_asked_about(): void
    {
        $old = Account::factory()->create(['kind' => Account::SAVINGS]);
        $this->typed($old, 1000, '2026-09-01 23:59:59');
        $this->typed($old, 1200, '2026-10-01 23:59:59');

        $this->assertSame(0, $this->needsYou()['off_by']['count']);
        // B8: its last check (1 Oct) is itself outside the 60-day window Needs you asks about: no word either way
        $this->show($old)->assertJsonPath('status.state', 'none');

        // One within the last 60 days, compared with the check before it however old
        $this->typed($old, 1300, '2026-12-10 23:59:59');
        $this->assertSame([$old->id], array_column(array_column($this->needsYou()['off_by']['items'], 'account'), 'id'));
    }

    public function test_the_activity_says_how_each_check_compares(): void
    {
        $first = BalanceCheck::sole();
        $early = $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:00'), 900);
        $late = $this->smsCheck($this->spend($this->everyday, 50, '2026-12-03 15:00:00'), 826.6);
        $marked = $this->smsCheck($this->spend($this->everyday, 20, '2026-12-04 09:00:00'), 800);
        $marked->update(['accepted_at' => now()]);
        $matching = $this->smsCheck($this->spend($this->everyday, 10, '2026-12-05 09:00:00'), 790);

        $items = collect($this->actingAs(User::factory()->create())->getJson("/api/v1/accounts/{$this->everyday->id}/activity")->assertOk()->json('items'))
            ->where('type', 'check')
            ->mapWithKeys(fn (array $item) => [$item['id'] => [$item['state'], $item['difference']]])
            ->all();

        $this->assertSame([
            $matching->id => ['matches', 0],
            $marked->id => ['accepted', -6.6],
            // Only a day's end is compared; the day's earlier check has no word of its own when the day is off
            $late->id => ['off', -23.4],
            $early->id => [null, null],
            $first->id => [null, null],
        ], $items);
    }

    public function test_needs_you_lists_accounts_off_and_cards_due(): void
    {
        $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:00'), 876.6);
        $card = $this->card(statementDay: 1, dueDay: 23);
        $this->spend($card, 2960, '2026-11-20 10:00:00');

        $this->actingAs(User::factory()->create())
            ->getJson('/api/v1/home')
            ->assertOk()
            ->assertJsonPath('data.needs_you.off_by', ['count' => 1, 'items' => [[
                'account' => ['id' => $this->everyday->id, 'name' => 'Everyday', 'kind' => 'current', 'currency' => 'AED'],
                'check_id' => BalanceCheck::query()->latest('id')->value('id'),
                'day' => '2026-12-03',
                'bank' => 876.6,
                'app' => 900,
                'difference' => -23.4,
            ]]])
            ->assertJsonPath('data.needs_you.due_soon', ['count' => 1, 'items' => [[
                'account' => ['id' => $card->id, 'name' => 'Travel card', 'kind' => 'credit_card', 'currency' => 'AED'],
                'amount' => 2960,
                'on' => '2026-12-23',
            ]]]);
    }

    public function test_without_accounts_needs_you_has_neither(): void
    {
        Account::query()->delete();

        $needsYou = $this->needsYou();

        $this->assertSame(['count' => 0, 'items' => []], $needsYou['off_by']);
        $this->assertSame(['count' => 0, 'items' => []], $needsYou['due_soon']);
    }

    public function test_a_card_is_due_soon_from_5_days_before_its_due_date_until_it_is_paid(): void
    {
        // Statement on the 10th, due on the 25th: owed 1,200 at the end of 10 Dec, the spending after it is next month's
        $card = $this->card(statementDay: 10, dueDay: 25);
        $this->spend($card, 1200, '2026-12-05 10:00:00');
        $this->spend($card, 300, '2026-12-12 10:00:00');

        $due = fn (string $today) => app(Ledger::class)->dueSoon([$card], Carbon::parse($today))[$card->id] ?? null;

        $this->assertNull($due('2026-12-19'));
        $this->assertSame(['amount' => 1200.0, 'on' => '2026-12-25', 'statement' => '2026-12-10'], $due('2026-12-20'));
        $this->assertSame(1200.0, $due('2026-12-25')['amount']);
        $this->assertNull($due('2026-12-26'));

        // Paid in part from another account, and a refund: what's left
        $this->leg($card, 700, '2026-12-15 09:00:00');
        $this->spend($card, -100, '2026-12-16 09:00:00');
        $this->assertSame(400.0, $due('2026-12-20')['amount']);

        // Paid in full
        $this->leg($card, 400, '2026-12-18 09:00:00');
        $this->assertNull($due('2026-12-20'));
    }

    public function test_what_was_owed_on_the_statement_day_is_read_from_the_checks_before_it(): void
    {
        $card = $this->card(statementDay: 10, dueDay: 25);
        $this->typed($card, 500, '2026-11-30 23:59:59');
        $this->spend($card, 100, '2026-12-05 10:00:00');

        $this->assertSame(600.0, app(Ledger::class)->dueSoon([$card], Carbon::parse('2026-12-21'))[$card->id]['amount']);
    }

    public function test_a_card_without_its_days_or_with_nothing_owed_is_never_due(): void
    {
        $noDays = Account::factory()->create(['kind' => Account::CREDIT_CARD]);
        $this->spend($noDays, 500, '2026-12-05 10:00:00');
        $nothingOwed = $this->card(statementDay: 10, dueDay: 25);

        $this->assertSame([], app(Ledger::class)->dueSoon([$noDays, $nothingOwed], Carbon::parse('2026-12-21')));
    }

    public function test_the_statement_and_due_days_roll_over_months(): void
    {
        // Statement on the 31st, due on the 5th: in February the statement is on its last day
        $card = $this->card(statementDay: 31, dueDay: 5);

        $this->assertSame('2026-11-30', $card->statementDate(Carbon::parse('2026-12-04'))->toDateString());
        $this->assertSame('2026-12-05', $card->dueDateAfter(Carbon::parse('2026-11-30'))->toDateString());
        $this->assertSame('2027-02-28', $card->statementDate(Carbon::parse('2027-03-02'))->toDateString());
        $this->assertSame('2027-03-05', $card->dueDateAfter(Carbon::parse('2027-02-28'))->toDateString());
    }

    public function test_the_account_page_and_list_say_what_a_card_has_due(): void
    {
        $card = $this->card(statementDay: 10, dueDay: 23);
        $this->spend($card, 2960, '2026-12-05 10:00:00');
        $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:00'), 876.6);

        $this->show($card)->assertJsonPath('due', ['amount' => 2960, 'on' => '2026-12-23']);

        $accounts = collect($this->getJson('/api/v1/accounts')->assertOk()->json('groups'))->flatMap(fn (array $group) => $group['accounts'])->keyBy('id');
        $this->assertSame(['amount' => 2960, 'on' => '2026-12-23'], $accounts[$card->id]['due']);
        $this->assertNull($accounts[$card->id]['off_by']);
        $this->assertSame(['difference' => -23.4, 'day' => '2026-12-03', 'check_id' => BalanceCheck::query()->latest('id')->value('id')], $accounts[$this->everyday->id]['off_by']);
        $this->assertNull($accounts[$this->everyday->id]['due']);
    }

    public function test_the_sidebar_points_at_accounts_off_or_due(): void
    {
        $card = $this->card(statementDay: 10, dueDay: 23);
        $this->spend($card, 2960, '2026-12-05 10:00:00');
        $savings = Account::factory()->create(['name' => 'Rainy day', 'kind' => Account::SAVINGS]);
        $this->smsCheck($this->spend($this->everyday, 100, '2026-12-03 10:00:00'), 876.6);

        $attention = collect(app(AccountService::class)->navigation())->pluck('attention', 'id')->all();

        $this->assertSame([$this->everyday->id => true, $savings->id => false, $card->id => true], $attention);
    }

    public function test_what_needs_a_look_takes_three_queries_however_many_accounts_and_transactions(): void
    {
        $queries = function (): array {
            $accounts = app(Ledger::class)->withBalances(Account::query()->open());

            DB::flushQueryLog();
            DB::enableQueryLog();
            app(AccountService::class)->attention($accounts);
            $log = DB::getQueryLog();
            DB::disableQueryLog();

            return $log;
        };

        $this->busyAccount($this->everyday);
        $one = $queries();
        $this->assertCount(3, $one);

        foreach ([Account::SAVINGS, Account::CASH, Account::CREDIT_CARD, Account::CREDIT_CARD, Account::INVESTMENT] as $kind) {
            $this->busyAccount(Account::factory()->create(['kind' => $kind, 'statement_day' => 10, 'due_day' => 23]));
        }
        $this->busyAccount($this->everyday);

        $many = $queries();
        $this->assertCount(3, $many);

        // Plain SQL MySQL and MariaDB run as well as SQLite: nothing SQLite-only
        foreach ($many as $query) {
            $this->assertDoesNotMatchRegularExpression('/strftime|julianday|datetime\(|\|\||json_|ifnull/i', $query['query']);
        }

        // Only what the last 60 days need: the checks and transactions before then come as one row per account at most
        $this->assertStringContainsString('union all', strtolower($many[2]['query']));
    }

    public function test_with_no_compared_account_nothing_is_read(): void
    {
        $fund = Account::factory()->create(['kind' => Account::INVESTMENT]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $attention = app(AccountService::class)->attention([$fund]);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(['off_by' => [], 'due' => []], $attention);
        $this->assertSame(0, $count);
    }

    /**
     * @return array<int, array<string, mixed>> the account's check days since November
     */
    private function days(?Account $account = null): array
    {
        $account ??= $this->everyday;

        return app(Ledger::class)->gaps([$account], Carbon::parse('2026-11-01'))[$account->id];
    }

    private function needsYou(): array
    {
        return app(HomeService::class)->getNeedsYou(collect());
    }

    private function show(Account $account)
    {
        return $this->actingAs(User::factory()->create())->getJson("/api/v1/accounts/{$account->id}")->assertOk();
    }

    private function card(int $statementDay, int $dueDay): Account
    {
        return Account::factory()->create(['name' => 'Travel card', 'kind' => Account::CREDIT_CARD, 'credit_limit' => 10000, 'statement_day' => $statementDay, 'due_day' => $dueDay]);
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

    // Money paid into an account from another one: a transfer leg
    private function leg(Account $account, float $amount, string $at): Transaction
    {
        return Transaction::factory()->create([
            'amount' => $amount,
            'brand_id' => null,
            'kind' => Transaction::TRANSFER,
            'account_id' => $account->id,
            'direction' => Transaction::IN,
            'created_at' => $at,
        ]);
    }

    // A check read from the SMS of $transaction: the balance right after it, as the bank shows it. THE PLACEMENT
    // RULE: a timed transaction's own moment; a midnight one (no real SMS here to time it by) falls to the end of
    // its day, after everything else that day.
    private function smsCheck(Transaction $transaction, float $balance): BalanceCheck
    {
        $createdAt = $transaction->created_at->format('Y-m-d H:i:s');
        $at = $transaction->created_at->format('H:i:s') === '00:00:00'
            ? $transaction->created_at->format('Y-m-d') . ' 23:59:59'
            : $createdAt;

        return BalanceCheck::create([
            'account_id' => $transaction->account_id,
            'at' => $at,
            'transaction_id' => $transaction->id,
            'balance' => $balance,
            'source' => BalanceCheck::SMS,
        ]);
    }

    private function typed(Account $account, float $balance, string $at): BalanceCheck
    {
        return BalanceCheck::create(['account_id' => $account->id, 'at' => $at, 'balance' => $balance, 'source' => BalanceCheck::TYPED]);
    }

    // A month of spending and checks, some well before the last 60 days
    private function busyAccount(Account $account): void
    {
        $this->typed($account, 5000, '2026-08-01 23:59:59');

        foreach (['2026-08-10', '2026-09-15', '2026-11-28', '2026-12-03', '2026-12-12'] as $i => $day) {
            $this->smsCheck($this->spend($account, 10 + $i, "{$day} 10:00:00"), 4000 - $i);
            $this->spend($account, 5, "{$day} 18:00:00");
        }
    }
}
