<?php

namespace Tests\Feature\Currencies;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\AI\AnswerCards;
use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\AddTransaction;
use App\Domains\AI\Mcp\Tools\AddTransfer;
use App\Domains\AI\Mcp\Tools\ApplyImport;
use App\Domains\AI\Mcp\Tools\Balance;
use App\Domains\AI\Mcp\Tools\ListAccounts;
use App\Domains\AI\Mcp\Tools\Overview;
use App\Domains\AI\Mcp\Tools\PreviewImport;
use App\Domains\AI\Mcp\Tools\Spending;
use App\Domains\AI\Mcp\Tools\UndoChange;
use App\Domains\AI\Mcp\Tools\UpdateTransaction;
use App\Domains\AI\Services\LookupService;
use App\Domains\AI\Tools\Balance as AskBalance;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Currency\Jobs\FetchExchangeRates;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AI\Mcp\ActsAsAnAiApp;
use Tests\TestCase;

/**
 * AI apps and accounts in other currencies: each account's currency and its balance in the main one, transfers
 * between two currencies, and transactions an app adds, changes or imports counted in the main currency, undone
 * exactly. Invented accounts and amounts.
 */
class CurrencyToolsTest extends TestCase
{
    use ActsAsAnAiApp;
    use RefreshDatabase;

    private Account $everyday;
    private Account $dollars;
    private Brand $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        config(['hisabi.currency' => 'AED']);
        Http::preventStrayRequests();
        Bus::fake([FetchExchangeRates::class]);

        $this->connect('Claude');
        $this->everyday = Account::factory()->create(['name' => 'Everyday', 'kind' => Account::CURRENT]);
        BalanceCheck::create(['account_id' => $this->everyday->id, 'at' => '2026-12-01 23:59:59', 'balance' => 5000, 'source' => BalanceCheck::TYPED]);
        $this->dollars = Account::factory()->create(['name' => 'Dollar account', 'kind' => Account::CURRENT, 'currency' => 'USD']);
        BalanceCheck::create(['account_id' => $this->dollars->id, 'at' => '2026-12-01 23:59:59', 'balance' => 1000, 'source' => BalanceCheck::TYPED]);
        $this->shop = Brand::factory()->create([
            'name' => 'Corner Shop',
            'category_id' => Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES])->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_accounts_and_their_balances_say_their_currency_and_what_they_are_in_the_main_one(): void
    {
        $kuwait = Account::factory()->create(['name' => 'Kuwait cash', 'kind' => Account::CASH, 'currency' => 'KWD']);
        BalanceCheck::create(['account_id' => $kuwait->id, 'at' => '2026-12-01 23:59:59', 'balance' => 100, 'source' => BalanceCheck::TYPED]);

        HisabiServer::tool(ListAccounts::class, [])->assertOk()->assertStructuredContentPaths([
            'accounts.0.name' => 'Dollar account',
            'accounts.0.currency' => 'USD',
            'accounts.0.balance' => 1000,
            'accounts.0.balance_main' => 3672.5,
            'accounts.1.name' => 'Everyday',
            'accounts.1.currency' => 'AED',
            'accounts.1.balance_main' => 5000,
            'accounts.2.currency' => 'KWD',
            'accounts.2.balance' => 100,
            'accounts.2.balance_main' => null,
            'currency' => 'AED',
        ]);

        HisabiServer::tool(Balance::class, ['account' => 'Dollar account'])->assertOk()->assertStructuredContentPaths([
            'account' => 'Dollar account',
            'account_currency' => 'USD',
            'balance' => 1000,
            'balance_main' => 3672.5,
            'currency' => 'AED',
        ]);

        // Net worth in the main currency, the dinars left out until they have a rate, and asked about
        HisabiServer::tool(Balance::class, [])->assertOk()->assertStructuredContentPaths(['kind' => 'net_worth', 'from' => 'accounts', 'balance' => 8672.5]);
        HisabiServer::tool(Overview::class, [])->assertOk()->assertStructuredContentPath('needs_you', fn (array $items) => collect($items)->contains(
            fn (array $item) => $item === ['kind' => 'currencies_without_rate', 'count' => 1, 'currencies' => ['KWD']]
        ));
    }

    public function test_the_kiosks_ask_claude_stages_a_dollar_accounts_balance_card_in_its_own_currency(): void
    {
        $cards = new AnswerCards;

        AskBalance::stageAccount(app(LookupService::class), $cards, $this->dollars);

        $this->assertSame('USD', $cards->pick(['c1'])[0]['currency']);
    }

    public function test_transaction_rows_say_the_currency_only_when_their_account_has_no_rate_at_all(): void
    {
        $kuwait = Account::factory()->create(['name' => 'Kuwait cash', 'kind' => Account::CASH, 'currency' => 'KWD']);
        // No rate at all for KWD: base_amount stays null, so the row must say its own currency
        Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $kuwait->id, 'amount' => 10, 'created_at' => '2026-12-19 09:00:00']);
        // USD is pegged, so it always has a rate: the row is already in the main currency
        Transaction::factory()->create(['brand_id' => $this->shop->id, 'account_id' => $this->dollars->id, 'amount' => 20, 'created_at' => '2026-12-19 10:00:00']);

        $rows = app(LookupService::class)
            ->transactionList(Carbon::parse('2026-12-01')->startOfDay(), Carbon::parse('2026-12-20')->endOfDay(), 'expenses', null, null, 'latest', 5)['rows']
            ->values();

        $this->assertSame(['amount' => 73.45, 'currency' => null], collect($rows[0])->only(['amount', 'currency'])->all());
        $this->assertSame(['amount' => 10.0, 'currency' => 'KWD'], collect($rows[1])->only(['amount', 'currency'])->all());
    }

    public function test_add_transfer_between_two_currencies_takes_what_arrived_and_undo_takes_it_away(): void
    {
        $before = $this->snapshot();

        HisabiServer::tool(AddTransfer::class, ['from' => 'Everyday', 'to' => 'Dollar account', 'amount' => 3672.5, 'date' => '2026-12-18'])
            ->assertHasErrors(['Everyday is in AED and Dollar account in USD: give received_amount, how much arrived in USD.']);

        $response = HisabiServer::tool(AddTransfer::class, ['from' => 'Everyday', 'to' => 'Dollar account', 'amount' => 3672.5, 'received_amount' => 1000, 'date' => '2026-12-18'])
            ->assertOk()
            ->assertStructuredContentPaths(['transfer.amount' => 3672.5, 'transfer.received_amount' => 1000]);

        $transfer = Transfer::sole();
        $this->assertSame([3672.5, 3672.5], [$transfer->outTransaction->base_amount, $transfer->inTransaction->base_amount]);
        $this->assertSame(1000.0, $transfer->inTransaction->amount);
        HisabiServer::tool(ListAccounts::class, [])->assertOk()->assertStructuredContentPaths(['accounts.0.balance' => 2000, 'accounts.0.balance_main' => 7345, 'accounts.1.balance' => 1327.5]);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($response, 'change.group')])->assertOk();
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_what_an_app_adds_changes_or_imports_on_a_dollar_account_counts_in_the_main_currency_and_undoes_exactly(): void
    {
        $added = HisabiServer::tool(AddTransaction::class, ['amount' => 10, 'brand' => 'Corner Shop', 'date' => '2026-12-18', 'account' => 'Dollar account'])->assertOk();
        $transaction = Transaction::sole();
        $this->assertSame([10.0, 36.725], [$transaction->amount, $transaction->base_amount]);
        HisabiServer::tool(Spending::class, ['from' => '2026-12-01', 'to' => '2026-12-20'])->assertOk()->assertStructuredContentPath('total', 36.73);

        $before = $this->snapshot();
        $updated = HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'amount' => 20])->assertOk();
        $this->assertSame(73.45, $transaction->fresh()->base_amount);
        $moved = HisabiServer::tool(UpdateTransaction::class, ['id' => $transaction->id, 'account' => 'Everyday'])->assertOk();
        $this->assertSame(20.0, $transaction->fresh()->base_amount);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($moved, 'change.group')])->assertOk();
        $this->assertSame([$this->dollars->id, 73.45], [$transaction->fresh()->account_id, $transaction->fresh()->base_amount]);
        HisabiServer::tool(UndoChange::class, ['group' => $this->value($updated, 'change.group')])->assertOk();
        $this->assertEquals($before, $this->snapshot());

        // A statement of the dollar account: its lines are dollars
        $previewId = $this->value(HisabiServer::tool(PreviewImport::class, ['account' => 'Dollar account', 'lines' => [
            ['date' => '2026-12-19', 'amount' => 30, 'description' => 'POS CORNER SHOP', 'brand' => 'Corner Shop'],
        ]])->assertOk(), 'preview_id');
        $imported = HisabiServer::tool(ApplyImport::class, ['preview_id' => $previewId])->assertOk();
        $line = Transaction::query()->whereDate('created_at', '2026-12-19')->sole();
        $this->assertSame([$this->dollars->id, 30.0, 110.175], [$line->account_id, $line->amount, $line->base_amount]);

        HisabiServer::tool(UndoChange::class, ['group' => $this->value($imported, 'change.group')])->assertOk();
        HisabiServer::tool(UndoChange::class, ['group' => $this->value($added, 'change.group')])->assertOk();
        $this->assertSame(0, Transaction::count());
    }
}
