<?php

namespace Database\Seeders;

use App\Contracts\SmsTransactionProcessor;
use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Account\Services\BalanceReader;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Currency\Models\ExchangeRate;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Domains\Transfer\Services\TransferService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class DemoAccountSeeder extends Seeder
{
    /**
     * The demo's accounts, all invented (names, numbers, limits and balances): the repo is public.
     */
    private const ACCOUNTS = [
        // 101 is what its bank's SMS show of the account number ("101XXX48XXX21"); 4821 is its debit card
        'everyday' => ['name' => 'Everyday', 'kind' => Account::CURRENT, 'numbers' => ['4821', '1290', '101'], 'start' => 12000],
        'rainy' => ['name' => 'Rainy day', 'kind' => Account::SAVINGS, 'numbers' => ['7730'], 'start' => 20000],
        'travel' => ['name' => 'Travel card', 'kind' => Account::CREDIT_CARD, 'numbers' => ['9048'], 'credit_limit' => 30000, 'statement_day' => 24, 'due_day' => 15, 'start' => 0],
        'cashback' => ['name' => 'Cashback card', 'kind' => Account::CREDIT_CARD, 'numbers' => ['3307'], 'credit_limit' => 15000, 'statement_day' => 5, 'due_day' => 28, 'start' => 0],
        // In US dollars ('start' is what it held in the main currency)
        'fund' => ['name' => 'Index fund', 'kind' => Account::INVESTMENT, 'currency' => 'USD', 'start' => 35000],
        'home' => ['name' => 'Home', 'kind' => Account::PROPERTY, 'start' => 1350000],
        'loan' => ['name' => 'Home loan', 'kind' => Account::LOAN, 'due_day' => 1, 'start' => 980000],
    ];

    // Moved from the current account into savings each month, the day after the salary lands
    private const MONTHLY_SAVING = 1000;

    // What the bank's SMS on one day says the current account holds, against what Hisabi adds up to (invented)
    private const OFF_BY = -23.40;

    // Money in from another bank, read from its SMS, that waits for its other side; and cash taken out at an ATM (invented)
    private const CREDITED = 1850;
    private const WITHDRAWN = 300;

    // The index fund's dollars in the main currency (the dirham's peg); the demo never asks a rates service
    private const USD_RATE = 3.6725;

    // Dividends paid into the index fund each quarter, and dollars bought for it from the current account (invented)
    private const FUND_DIVIDENDS = [42.18, 47.65, 51.30, 55.02, 58.41, 61.77, 64.90, 68.25];
    private const FUND_TOP_UP = 1000;

    // Which account each category's spending is on; income and bills on the current account, most spending on the cards
    private const CATEGORY_ACCOUNTS = [
        'Income' => 'everyday',
        'Housing' => 'everyday',
        'Utilities & Telecom' => 'everyday',
        'Savings' => 'everyday',
        'Investments' => 'everyday',
        'Transportation' => 'everyday',
        'Groceries' => 'cashback',
        'Healthcare' => 'cashback',
        'Personal Care' => 'cashback',
        'Entertainment' => 'cashback',
        'Dining & Restaurants' => 'travel',
        'Shopping' => 'travel',
    ];

    private const BRAND_ACCOUNTS = [
        'Uber' => 'travel',
        'Careem' => 'travel',
        'Car Service' => 'travel',
        'Health Insurance' => 'everyday',
    ];

    private const ICONS = [
        'Income' => 'coins',
        'Housing' => 'house',
        'Groceries' => 'shopping-cart',
        'Dining & Restaurants' => 'fork-knife',
        'Transportation' => 'car',
        'Utilities & Telecom' => 'lightning',
        'Shopping' => 't-shirt',
        'Entertainment' => 'film-slate',
        'Healthcare' => 'first-aid',
        'Personal Care' => 'scissors',
        'Savings' => 'bank',
        'Investments' => 'trend-up',
    ];

    /** @var array<string, Account> */
    private array $accounts = [];

    /** @var array<int, array{0: ?int, 1: string}> brand id => [account id, direction] */
    private array $placement = [];

    /** @var array<string, float> 'Y-m-d' => dollars moved into the index fund that day */
    private array $fundTopUps = [];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Create categories with brands
        $income = $this->createIncome();
        $housing = $this->createHousing();
        $groceries = $this->createGroceries();
        $dining = $this->createDining();
        $transportation = $this->createTransportation();
        $utilities = $this->createUtilities();
        $shopping = $this->createShopping();
        $entertainment = $this->createEntertainment();
        $healthcare = $this->createHealthcare();
        $personalCare = $this->createPersonalCare();
        $savings = $this->createSavings();
        $investment = $this->createInvestment();

        // Accounts start the day before the first transaction
        $start = Carbon::now()->subMonths(23)->startOfMonth();
        $this->createAccounts($start->copy()->subDay());
        $this->placeBrands();

        // Each category gets its own icon, so the demo reads like a real install
        foreach (self::ICONS as $name => $icon) {
            Category::query()->where('name', $name)->update(['icon' => $icon]);
        }

        // Generate transactions for the past 2 years (24 months)
        $this->generateTransactions($income, $housing, $groceries, $dining, $transportation, $utilities, $shopping, $entertainment, $healthcare, $personalCare, $savings, $investment);

        // The month's random days can land after today; a demo never shows what hasn't happened
        Transaction::query()->where('created_at', '>', now())->delete();

        $this->payCards($start);
        $this->moveToSavings($start);
        $this->investInDollars($income, $start);
        $this->valueByHand($start);
        $this->leaveSomethingToCheck();
        $this->readBalancesFromSms();
    }

    private function createAccounts(Carbon $startedOn): void
    {
        $position = [];

        foreach (self::ACCOUNTS as $key => $details) {
            // The travel card's payment is due in a few days, so Needs you and its page say so
            if ($key === 'travel') {
                [$details['statement_day'], $details['due_day']] = self::daysDueSoon();
            }

            $group = Account::groupOf($details['kind']);
            $this->accounts[$key] = Account::create([
                'name' => $details['name'],
                'kind' => $details['kind'],
                'currency' => $details['currency'] ?? config('hisabi.currency'),
                'numbers' => $details['numbers'] ?? [],
                'credit_limit' => $details['credit_limit'] ?? null,
                'statement_day' => $details['statement_day'] ?? null,
                'due_day' => $details['due_day'] ?? null,
                'position' => $position[$group] = ($position[$group] ?? 0) + 1,
            ]);

            $this->check($key, $this->inAccountCurrency($key, $details['start']), $startedOn);
        }
    }

    /**
     * The index fund is in dollars: a dividend into it each quarter (income, counted in the main currency at the
     * day's rate), and dollars bought for it from the current account twice (a transfer between two currencies,
     * what left in dirhams and what arrived in dollars). The rates for those days are stored as a fetched day's would
     * be; the dollar's is its peg, so nothing is ever asked of a rates service.
     */
    private function investInDollars(Category $income, Carbon $start): void
    {
        $fund = $this->accounts['fund'];
        $dividends = Brand::create(['name' => 'Fund Dividends', 'category_id' => $income->id]);
        $days = [];

        foreach (self::FUND_DIVIDENDS as $quarter => $amount) {
            $day = $start->copy()->addMonthsNoOverflow(3 * $quarter + 2)->endOfMonth()->setTime(12, 0);

            if ($day->gt(now())) {
                break;
            }

            Transaction::create([
                'brand_id' => $dividends->id,
                'amount' => $amount,
                'note' => 'Quarterly dividend',
                'created_at' => $day,
                'updated_at' => $day,
                'account_id' => $fund->id,
                'direction' => Transaction::IN,
            ]);
            $days[] = $day->toDateString();
        }

        $transfers = app(TransferService::class);

        foreach ([now()->subMonthsNoOverflow(7)->day(20)->setTime(10, 0), now()->subMonthsNoOverflow(2)->day(20)->setTime(10, 0)] as $day) {
            $transfers->create(
                $this->accounts['everyday']->id,
                $fund->id,
                round(self::FUND_TOP_UP * self::USD_RATE, 2),
                self::FUND_TOP_UP,
                $day->format('Y-m-d H:i:s'),
                'Dollars for the index fund',
            );
            $this->fundTopUps[$day->toDateString()] = self::FUND_TOP_UP;
            $days[] = $day->toDateString();
        }

        $this->storeDollarRates($days);
    }

    /**
     * @param  array<int, string>  $days
     */
    private function storeDollarRates(array $days): void
    {
        $now = now()->format('Y-m-d H:i:s');

        ExchangeRate::query()->insertOrIgnore(array_map(fn (string $day) => [
            'day' => $day,
            'currency' => 'USD',
            'rate' => self::USD_RATE,
            'source' => ExchangeRate::FETCHED,
            'created_at' => $now,
            'updated_at' => $now,
        ], array_values(array_unique($days))));

        app(ExchangeRates::class)->forgetRates();
    }

    // An amount in the main currency as the account holds it: the index fund's in dollars
    private function inAccountCurrency(string $key, float $amount): float
    {
        return ($this->accounts[$key]->currency ?? null) === 'USD' ? round($amount / self::USD_RATE, 2) : $amount;
    }

    // Each brand's account and direction, worked out once
    private function placeBrands(): void
    {
        foreach (Brand::query()->with('category')->get() as $brand) {
            $key = self::BRAND_ACCOUNTS[$brand->name] ?? self::CATEGORY_ACCOUNTS[$brand->category?->name] ?? null;

            $this->placement[$brand->id] = [
                $key ? $this->accounts[$key]->id : null,
                Transaction::directionFor($brand->category?->type),
            ];
        }
    }

    /**
     * Each card is paid from the current account on its due day: a transfer of what was owed on the statement day.
     * Taken in date order, so each statement sees the payments before it.
     */
    private function payCards(Carbon $start): void
    {
        $ledger = app(Ledger::class);
        $transfers = app(TransferService::class);
        $payments = [];

        foreach (['travel', 'cashback'] as $key) {
            $card = $this->accounts[$key];

            for ($statement = $start->copy()->day($card->statement_day); $statement->lte(now()); $statement->addMonthNoOverflow()) {
                // The first due day after the statement
                $due = $statement->copy()->day($card->due_day);
                $due = $due->lte($statement) ? $due->addMonthNoOverflow() : $due;

                if ($due->lte(now())) {
                    $payments[] = [$key, $statement->copy()->endOfDay(), $due->copy()->setTime(9, 0)];
                }
            }
        }

        usort($payments, fn ($a, $b) => $a[2] <=> $b[2]);

        foreach ($payments as [$key, $statement, $due]) {
            $card = $this->accounts[$key];
            $owed = $card->toShown($ledger->balanceAt($card, $statement));

            if ($owed <= 0) {
                continue;
            }

            $transfers->create($this->accounts['everyday']->id, $card->id, round($owed, 2), null, $due->format('Y-m-d H:i:s'));
        }
    }

    /**
     * A move from the current account into savings every month, the day after the salary.
     */
    private function moveToSavings(Carbon $start): void
    {
        $transfers = app(TransferService::class);

        for ($day = $start->copy()->day(2)->setTime(9, 30); $day->lte(now()); $day->addMonthNoOverflow()) {
            $transfers->create($this->accounts['everyday']->id, $this->accounts['rainy']->id, self::MONTHLY_SAVING, null, $day->format('Y-m-d H:i:s'), 'Monthly saving');
        }
    }

    /**
     * Something for Needs you to ask about: a move into savings whose money-out side was recorded at a savings
     * brand ("Looks like a transfer"), and money that left the current account days ago with no other side yet
     * ("Where did it go?").
     */
    private function leaveSomethingToCheck(): void
    {
        $carFund = Brand::query()->where('name', 'Car Fund')->first();
        $sentAt = now()->subDays(2)->setTime(10, 5);

        if ($carFund) {
            $this->createTransaction($carFund, 750, $sentAt, 'Car fund top-up');
        }

        Transaction::create([
            'amount' => 750,
            'created_at' => $sentAt->copy()->addMinute(),
            'account_id' => $this->accounts['rainy']->id,
            'direction' => Transaction::IN,
            'kind' => Transaction::TRANSFER,
        ]);

        Transaction::create([
            'amount' => 2000,
            'created_at' => now()->subDays(6)->setTime(11, 20),
            'account_id' => $this->accounts['everyday']->id,
            'direction' => Transaction::OUT,
            'kind' => Transaction::TRANSFER,
        ]);
    }

    /**
     * The savings account's statement each month says what's been moved into it, so its checks match (a savings
     * account's checks are compared with its transactions); the fund grows by what's invested, and a little market
     * movement each quarter; the home and its loan are valued twice a year.
     */
    private function valueByHand(Carbon $start): void
    {
        $ledger = app(Ledger::class);
        $saved = fn (Carbon $day) => $ledger->sum($ledger->ofAccount($this->accounts['rainy']->id)->where('kind', Transaction::TRANSFER)->where('created_at', '<=', $day));
        $invested = fn (Carbon $day) => $ledger->sum($ledger->ofType(Category::INVESTMENT)->where('created_at', '<=', $day));

        for ($day = $start->copy()->day(8)->endOfDay(), $month = 0; $day->lte(now()); $day->addMonthNoOverflow(), $month++) {
            $this->check('rainy', self::ACCOUNTS['rainy']['start'] + $saved($day), $day);

            if ($month % 3 === 2) {
                // Valued in dollars: what went in, grown a little, and the dollars bought for it so far
                $growth = 1 + 0.015 * ($month + 1) / 3;
                $toppedUp = array_sum(array_filter($this->fundTopUps, fn (float $dollars, string $on) => $on <= $day->toDateString(), ARRAY_FILTER_USE_BOTH));
                $this->check('fund', $this->inAccountCurrency('fund', (self::ACCOUNTS['fund']['start'] + $invested($day)) * $growth) + $toppedUp, $day);
                $this->storeDollarRates([$day->toDateString()]);
            }

            if ($month % 6 === 5) {
                $half = ($month + 1) / 6;
                $this->check('home', self::ACCOUNTS['home']['start'] + 25000 * $half, $day);
                $this->check('loan', self::ACCOUNTS['loan']['start'] - 30000 * $half, $day);
            }
        }
    }

    /**
     * A statement day about three weeks back and a due day a few days ahead (each from 1 to 28, so every month has it).
     *
     * @return array{0: int, 1: int}
     */
    private static function daysDueSoon(): array
    {
        $due = collect([3, 2, 4, 1, 5])->map(fn (int $days) => now()->addDays($days))->first(fn (Carbon $day) => $day->day <= 28);

        return [min(now()->subDays(20)->day, 28), $due->day];
    }

    /**
     * Bank SMS for the latest purchases on the current account and the travel card, each with the balance the bank
     * would write after it, read into balance checks the way a synced SMS is: they match, except the current
     * account's on one day a few days back, which says 23.40 less than Hisabi adds up to (Needs you: "off by").
     * Two more come through the SMS pipeline itself, as a synced message does: money credited from another bank,
     * a leg waiting for its other side (Needs you: "Where did it come from?"), and a cash withdrawal, which lands at
     * the Cash brand by its "Cash Withdrawal" alias. Oldest first, so each balance is worked out with the checks
     * before it.
     */
    private function readBalancesFromSms(): void
    {
        $ledger = app(Ledger::class);
        $reader = app(BalanceReader::class);
        $everyday = $this->accounts['everyday'];
        $travel = $this->accounts['travel'];

        $purchases = Transaction::query()
            ->with('brand')
            ->whereIn('account_id', [$everyday->id, $travel->id])
            ->where('kind', Transaction::STANDARD)
            ->where('direction', Transaction::OUT)
            ->where('created_at', '>=', now()->subDays(21)->startOfDay())
            ->where('created_at', '<', today())
            ->get();

        // A synced SMS is dated when it arrived; the demo's purchases all sit at midnight, where a check can't tell them apart
        foreach ($purchases as $transaction) {
            $transaction->update(['created_at' => $transaction->created_at->copy()->setTime(rand(8, 21), rand(0, 59), rand(0, 59))]);
        }

        $purchases = $purchases->sortBy(fn (Transaction $transaction) => [$transaction->created_at->format('Y-m-d H:i:s'), $transaction->id])->values();

        // The current account's last purchase at least four days ago is where the bank says otherwise
        $off = $purchases->where('account_id', $everyday->id)->filter(fn (Transaction $transaction) => $transaction->created_at->lte(now()->subDays(4)))->last();

        // The messages read through the pipeline, each given the balance the bank would write after it
        $synced = collect([
            [now()->subDays(5)->setTime(13, 42, 10), self::CREDITED, fn (string $balance) => 'Dear Customer, AED ' . number_format(self::CREDITED, 2) . " has been credited to your account 101XXX48XXX21 towards instant transfer. The available balance is AED {$balance}."],
            [now()->subDays(3)->setTime(18, 7, 45), -self::WITHDRAWN, fn (string $balance) => 'Cash Withdrawal of AED ' . number_format(self::WITHDRAWN, 2) . " with Debit Card ending 4821 at EXAMPLE BANK ATM, DUBAI. Avl Bal is AED {$balance}."],
        ]);

        $timeline = $purchases
            ->map(fn (Transaction $transaction) => [$transaction->created_at, $transaction])
            ->concat($synced->map(fn (array $message) => [$message[0], $message]))
            ->sortBy(fn (array $item) => $item[0]->format('Y-m-d H:i:s'))
            ->values();

        foreach ($timeline as [$at, $transaction]) {
            if (is_array($transaction)) {
                [, $flow, $body] = $transaction;
                $balance = number_format($ledger->balanceAt($everyday, $at) + $flow, 2);

                app(SmsTransactionProcessor::class)->processMessage($body($balance), $at->format('Y-m-d H:i:s'), ['sender' => 'EmiratesNBD', 'received_at' => $at]);

                continue;
            }

            $card = $transaction->account_id === $travel->id;
            $account = $card ? $travel : $everyday;
            $shown = $account->toShown($ledger->balanceAt($account, $transaction->created_at, $transaction->id)) + ($transaction->is($off) ? self::OFF_BY : 0);
            $amount = number_format($transaction->amount, 2, '.', '');
            $merchant = strtoupper($transaction->brand?->name ?? 'SHOP');

            Sms::create([
                'body' => $card
                    ? "Payment of AED {$amount} to {$merchant} with Credit Card ending 9048. Avl Cr. Limit is AED " . number_format($account->credit_limit - $shown, 2) . '.'
                    : "Purchase of AED {$amount} with Debit Card ending 4821 at {$merchant}, DUBAI. Avl Balance is AED " . number_format($shown, 2) . '.',
                'meta' => [
                    'body' => $card ? 'Payment of AED {amount} to {brand} with {card}.' : 'Purchase of AED {amount} with {card} at {brand},',
                    'data' => ['amount' => $amount, 'brand' => $merchant, 'card' => $card ? 'Credit Card ending 9048' : 'Debit Card ending 4821'],
                ],
                'transaction_id' => $transaction->id,
            ]);

            $reader->follow([$transaction->id]);
        }
    }

    private function check(string $key, float $balance, Carbon $day): void
    {
        BalanceCheck::create([
            'account_id' => $this->accounts[$key]->id,
            'at' => $day->format('Y-m-d') . ' 23:59:59',
            'balance' => round($balance, 2),
            'source' => BalanceCheck::TYPED,
        ]);
    }

    private function createIncome(): Category
    {
        $category = Category::create([
            'name' => 'Income',
            'type' => Category::INCOME,
            'color' => 'green',
        ]);

        $category->brands()->createMany([
            ['name' => 'Monthly Salary'],
            ['name' => 'Bonus'],
            ['name' => 'Freelance Income'],
        ]);

        return $category;
    }

    private function createHousing(): Category
    {
        $category = Category::create([
            'name' => 'Housing',
            'type' => Category::EXPENSES,
            'color' => 'blue',
        ]);

        $category->brands()->createMany([
            ['name' => 'Apartment Rent'],
            ['name' => 'DEWA'],
            ['name' => 'Empower Chiller'],
            ['name' => 'Property Management'],
        ]);

        return $category;
    }

    private function createGroceries(): Category
    {
        $category = Category::create([
            'name' => 'Groceries',
            'type' => Category::EXPENSES,
            'color' => 'emerald',
        ]);

        $category->brands()->createMany([
            ['name' => 'Carrefour'],
            ['name' => 'Lulu Hypermarket'],
            ['name' => 'Spinneys'],
            ['name' => 'Union Coop'],
            ['name' => 'West Zone'],
            ['name' => 'Choithrams'],
            ['name' => 'Waitrose'],
            // Cash from the ATM, mostly spent at the market; the alias catches the bank's cash withdrawal SMS
            ['name' => 'Cash', 'aliases' => ['Cash Withdrawal']],
        ]);

        return $category;
    }

    private function createDining(): Category
    {
        $category = Category::create([
            'name' => 'Dining & Restaurants',
            'type' => Category::EXPENSES,
            'color' => 'orange',
        ]);

        $category->brands()->createMany([
            ['name' => 'Starbucks'],
            ['name' => 'Costa Coffee'],
            ['name' => 'McDonald\'s'],
            ['name' => 'KFC'],
            ['name' => 'Burger King'],
            ['name' => 'Subway'],
            ['name' => 'Tim Hortons'],
            ['name' => 'Shake Shack'],
            ['name' => 'Five Guys'],
            ['name' => 'Texas Roadhouse'],
            ['name' => 'Chili\'s'],
            ['name' => 'Applebee\'s'],
            ['name' => 'Paul Bakery'],
            ['name' => 'Cafe Bateel'],
            ['name' => 'Operation Falafel'],
            ['name' => 'Al Mallah'],
            ['name' => 'Zomato'],
            ['name' => 'Talabat'],
            ['name' => 'Deliveroo'],
        ]);

        return $category;
    }

    private function createTransportation(): Category
    {
        $category = Category::create([
            'name' => 'Transportation',
            'type' => Category::EXPENSES,
            'color' => 'purple',
        ]);

        $category->brands()->createMany([
            ['name' => 'ENOC'],
            ['name' => 'ADNOC'],
            ['name' => 'EPPCO'],
            ['name' => 'Salik'],
            ['name' => 'RTA'],
            ['name' => 'Uber'],
            ['name' => 'Careem'],
            ['name' => 'Dubai Metro'],
            ['name' => 'Car Insurance'],
            ['name' => 'Car Service'],
        ]);

        return $category;
    }

    private function createUtilities(): Category
    {
        $category = Category::create([
            'name' => 'Utilities & Telecom',
            'type' => Category::EXPENSES,
            'color' => 'cyan',
        ]);

        $category->brands()->createMany([
            ['name' => 'Etisalat'],
            ['name' => 'Du'],
            ['name' => 'Virgin Mobile'],
        ]);

        return $category;
    }

    private function createShopping(): Category
    {
        $category = Category::create([
            'name' => 'Shopping',
            'type' => Category::EXPENSES,
            'color' => 'pink',
        ]);

        $category->brands()->createMany([
            ['name' => 'Dubai Mall'],
            ['name' => 'Mall of the Emirates'],
            ['name' => 'IKEA'],
            ['name' => 'Home Centre'],
            ['name' => 'Centrepoint'],
            ['name' => 'H&M'],
            ['name' => 'Zara'],
            ['name' => 'Namshi'],
            ['name' => 'Noon'],
            ['name' => 'Amazon.ae'],
            ['name' => 'Sharaf DG'],
            ['name' => 'Jumbo Electronics'],
            ['name' => 'Virgin Megastore'],
            ['name' => 'Ace Hardware'],
        ]);

        return $category;
    }

    private function createEntertainment(): Category
    {
        $category = Category::create([
            'name' => 'Entertainment',
            'type' => Category::EXPENSES,
            'color' => 'red',
        ]);

        $category->brands()->createMany([
            ['name' => 'VOX Cinemas'],
            ['name' => 'Reel Cinemas'],
            ['name' => 'Netflix'],
            ['name' => 'OSN'],
            ['name' => 'Spotify'],
            ['name' => 'Dubai Parks & Resorts'],
            ['name' => 'IMG Worlds'],
            ['name' => 'Ski Dubai'],
            ['name' => 'Aquaventure'],
            ['name' => 'La Perle'],
        ]);

        return $category;
    }

    private function createHealthcare(): Category
    {
        $category = Category::create([
            'name' => 'Healthcare',
            'type' => Category::EXPENSES,
            'color' => 'rose',
        ]);

        $category->brands()->createMany([
            ['name' => 'Aster Clinic'],
            ['name' => 'Mediclinic'],
            ['name' => 'NMC Healthcare'],
            ['name' => 'Life Pharmacy'],
            ['name' => 'Aster Pharmacy'],
            ['name' => 'Boots Pharmacy'],
            ['name' => 'Health Insurance'],
        ]);

        return $category;
    }

    private function createPersonalCare(): Category
    {
        $category = Category::create([
            'name' => 'Personal Care',
            'type' => Category::EXPENSES,
            'color' => 'violet',
        ]);

        $category->brands()->createMany([
            ['name' => 'Fitness First'],
            ['name' => 'GymNation'],
            ['name' => 'Gents Salon'],
            ['name' => 'Ladies Salon'],
            ['name' => 'Spa'],
        ]);

        return $category;
    }

    private function createSavings(): Category
    {
        $category = Category::create([
            'name' => 'Savings',
            'type' => Category::SAVINGS,
            'color' => 'teal',
        ]);

        $category->brands()->createMany([
            ['name' => 'Emergency Fund'],
            ['name' => 'Vacation Fund'],
            ['name' => 'Home Down Payment'],
            ['name' => 'Car Fund'],
        ]);

        return $category;
    }

    private function createInvestment(): Category
    {
        $category = Category::create([
            'name' => 'Investments',
            'type' => Category::INVESTMENT,
            'color' => 'indigo',
        ]);

        $category->brands()->createMany([
            ['name' => 'Stocks - DFM'],
            ['name' => 'Stocks - NASDAQ'],
            ['name' => 'Cryptocurrency'],
            ['name' => 'Mutual Funds'],
            ['name' => 'Gold Investment'],
            ['name' => 'Real Estate Investment'],
        ]);

        return $category;
    }

    private function generateTransactions(
        Category $income,
        Category $housing,
        Category $groceries,
        Category $dining,
        Category $transportation,
        Category $utilities,
        Category $shopping,
        Category $entertainment,
        Category $healthcare,
        Category $personalCare,
        Category $savings,
        Category $investment
    ): void {
        // Generate for the past 2 years (24 months)
        for ($monthsAgo = 23; $monthsAgo >= 0; $monthsAgo--) {
            $startOfMonth = Carbon::now()->subMonths($monthsAgo)->startOfMonth();
            $endOfMonth = Carbon::now()->subMonths($monthsAgo)->endOfMonth();

            $this->generateMonthlyTransactions(
                $startOfMonth,
                $endOfMonth,
                $monthsAgo,
                $income,
                $housing,
                $groceries,
                $dining,
                $transportation,
                $utilities,
                $shopping,
                $entertainment,
                $healthcare,
                $personalCare,
                $savings,
                $investment
            );
        }
    }

    private function generateMonthlyTransactions(
        Carbon $startOfMonth,
        Carbon $endOfMonth,
        int $monthsAgo,
        Category $income,
        Category $housing,
        Category $groceries,
        Category $dining,
        Category $transportation,
        Category $utilities,
        Category $shopping,
        Category $entertainment,
        Category $healthcare,
        Category $personalCare,
        Category $savings,
        Category $investment
    ): void {
        // Income - Monthly salary (1st of each month)
        // Base salary set to ensure positive cash flow after expenses, savings, and investments
        // AED 32,000/month provides buffer for months with large annual expenses (insurance, etc.)
        $this->createTransaction(
            $income->brands()->where('name', 'Monthly Salary')->first(),
            27000,
            $startOfMonth->copy()->addDay(),
            'Monthly salary deposit'
        );

        // Housing - Rent (5th of each month)
        $this->createTransaction(
            $housing->brands()->where('name', 'Apartment Rent')->first(),
            5500,
            $startOfMonth->copy()->addDays(4),
            'Monthly apartment rent'
        );

        // Housing - DEWA (around 10th of each month)
        $this->createTransaction(
            $housing->brands()->where('name', 'DEWA')->first(),
            rand(350, 550),
            $startOfMonth->copy()->addDays(9),
            'Electricity and water bill'
        );

        // Housing - Chiller (around 15th of each month)
        $this->createTransaction(
            $housing->brands()->where('name', 'Empower Chiller')->first(),
            rand(400, 600),
            $startOfMonth->copy()->addDays(14),
            'Chiller charges'
        );

        // Utilities - Mobile (around 12th of each month)
        $etisalat = $utilities->brands()->where('name', 'Etisalat')->first();
        $this->createTransaction(
            $etisalat,
            199,
            $startOfMonth->copy()->addDays(11),
            'Mobile plan'
        );

        // Utilities - Internet (same day as mobile)
        $this->createTransaction(
            $etisalat,
            299,
            $startOfMonth->copy()->addDays(11),
            'Home internet'
        );

        $this->generateGroceryTransactions($groceries, $startOfMonth, $endOfMonth);
        $this->generateDiningTransactions($dining, $startOfMonth, $endOfMonth);
        $this->generateTransportationTransactions($transportation, $startOfMonth, $endOfMonth, $monthsAgo);
        $this->generateShoppingTransactions($shopping, $startOfMonth, $endOfMonth);
        $this->generateEntertainmentTransactions($entertainment, $startOfMonth, $endOfMonth, $monthsAgo);
        $this->generatePersonalCareTransactions($personalCare, $startOfMonth);
        $this->generateHealthcareTransactions($healthcare, $startOfMonth, $monthsAgo);
        $this->generateSavingsTransactions($savings, $startOfMonth, $monthsAgo);
        $this->generateInvestmentTransactions($investment, $startOfMonth, $monthsAgo);
        $this->generateSpecialTransactions($income, $transportation, $shopping, $entertainment, $startOfMonth, $monthsAgo);
    }

    private function generateGroceryTransactions(Category $groceries, Carbon $startOfMonth, Carbon $endOfMonth): void
    {
        $groceryBrands = $groceries->brands()->pluck('id', 'name');

        // Weekly shopping (4 times a month)
        for ($week = 0; $week < 4; $week++) {
            $day = $startOfMonth->copy()->addDays(7 * $week + rand(1, 6));
            if ($day <= $endOfMonth) {
                $brandChoice = ['Carrefour', 'Lulu Hypermarket', 'Spinneys', 'Union Coop'][rand(0, 3)];
                $this->createTransaction(
                    Brand::find($groceryBrands[$brandChoice]),
                    rand(250, 550),
                    $day,
                    'Weekly grocery shopping'
                );
            }
        }

        // Small purchases (8-10 times a month)
        for ($i = 0; $i < rand(8, 10); $i++) {
            $day = $startOfMonth->copy()->addDays(rand(1, $endOfMonth->day));
            $brandChoice = ['Carrefour', 'Spinneys', 'West Zone', 'Choithrams'][rand(0, 3)];
            $this->createTransaction(
                Brand::find($groceryBrands[$brandChoice]),
                rand(30, 120),
                $day,
                'Quick grocery run'
            );
        }
    }

    private function generateDiningTransactions(Category $dining, Carbon $startOfMonth, Carbon $endOfMonth): void
    {
        $diningBrands = $dining->brands()->pluck('id', 'name');

        // Coffee (3-4 times a week)
        $coffeeDays = rand(12, 16);
        for ($i = 0; $i < $coffeeDays; $i++) {
            $day = $startOfMonth->copy()->addDays(rand(1, $endOfMonth->day));
            $brandChoice = ['Starbucks', 'Costa Coffee', 'Tim Hortons', 'Cafe Bateel'][rand(0, 3)];
            $this->createTransaction(
                Brand::find($diningBrands[$brandChoice]),
                rand(18, 45),
                $day
            );
        }

        // Fast food (2-3 times a week)
        for ($i = 0; $i < rand(8, 12); $i++) {
            $day = $startOfMonth->copy()->addDays(rand(1, $endOfMonth->day));
            $brandChoice = ['McDonald\'s', 'KFC', 'Burger King', 'Subway', 'Shake Shack'][rand(0, 4)];
            $this->createTransaction(
                Brand::find($diningBrands[$brandChoice]),
                rand(35, 85),
                $day
            );
        }

        // Restaurants (2-3 times a month)
        for ($i = 0; $i < rand(2, 3); $i++) {
            $day = $startOfMonth->copy()->addDays(rand(1, $endOfMonth->day));
            $brandChoice = ['Texas Roadhouse', 'Chili\'s', 'Applebee\'s', 'Operation Falafel'][rand(0, 3)];
            $this->createTransaction(
                Brand::find($diningBrands[$brandChoice]),
                rand(120, 280),
                $day,
                'Dinner out'
            );
        }

        // Food delivery (4-6 times a month)
        for ($i = 0; $i < rand(4, 6); $i++) {
            $day = $startOfMonth->copy()->addDays(rand(1, $endOfMonth->day));
            $brandChoice = ['Zomato', 'Talabat', 'Deliveroo'][rand(0, 2)];
            $this->createTransaction(
                Brand::find($diningBrands[$brandChoice]),
                rand(45, 95),
                $day,
                'Food delivery'
            );
        }
    }

    private function generateTransportationTransactions(Category $transportation, Carbon $startOfMonth, Carbon $endOfMonth, int $monthsAgo): void
    {
        $transportBrands = $transportation->brands()->pluck('id', 'name');

        // Fuel (2-3 times a month)
        for ($i = 0; $i < rand(2, 3); $i++) {
            $day = $startOfMonth->copy()->addDays(rand(1, $endOfMonth->day));
            $brandChoice = ['ENOC', 'ADNOC', 'EPPCO'][rand(0, 2)];
            $this->createTransaction(
                Brand::find($transportBrands[$brandChoice]),
                rand(150, 250),
                $day,
                'Petrol refill'
            );
        }

        // Salik (multiple times)
        for ($i = 0; $i < rand(15, 25); $i++) {
            $day = $startOfMonth->copy()->addDays(rand(1, $endOfMonth->day));
            $this->createTransaction(
                Brand::find($transportBrands['Salik']),
                4,
                $day,
                'Toll gate'
            );
        }

        // Ride hailing (3-5 times a month)
        for ($i = 0; $i < rand(3, 5); $i++) {
            $day = $startOfMonth->copy()->addDays(rand(1, $endOfMonth->day));
            $brandChoice = ['Uber', 'Careem'][rand(0, 1)];
            $this->createTransaction(
                Brand::find($transportBrands[$brandChoice]),
                rand(25, 65),
                $day,
                'Ride to destination'
            );
        }

        // Metro (5-10 times a month)
        for ($i = 0; $i < rand(5, 10); $i++) {
            $day = $startOfMonth->copy()->addDays(rand(1, $endOfMonth->day));
            $this->createTransaction(
                Brand::find($transportBrands['Dubai Metro']),
                rand(4, 8),
                $day,
                'Metro ride'
            );
        }
    }

    private function generateShoppingTransactions(Category $shopping, Carbon $startOfMonth, Carbon $endOfMonth): void
    {
        $shoppingBrands = $shopping->brands()->pluck('id', 'name');

        // Random purchases (2-4 times a month)
        for ($i = 0; $i < rand(2, 4); $i++) {
            $day = $startOfMonth->copy()->addDays(rand(1, $endOfMonth->day));
            $brands = ['Amazon.ae', 'Noon', 'Namshi', 'H&M', 'Zara', 'Sharaf DG', 'Jumbo Electronics'];
            $brandChoice = $brands[rand(0, count($brands) - 1)];
            $this->createTransaction(
                Brand::find($shoppingBrands[$brandChoice]),
                rand(150, 650),
                $day
            );
        }
    }

    private function generateEntertainmentTransactions(Category $entertainment, Carbon $startOfMonth, Carbon $endOfMonth, int $monthsAgo): void
    {
        $entertainmentBrands = $entertainment->brands()->pluck('id', 'name');

        // Streaming services (once a month)
        $this->createTransaction(
            Brand::find($entertainmentBrands['Netflix']),
            56,
            $startOfMonth->copy()->addDays(rand(1, 10)),
            'Netflix subscription'
        );
        $this->createTransaction(
            Brand::find($entertainmentBrands['Spotify']),
            19.99,
            $startOfMonth->copy()->addDays(rand(1, 10)),
            'Spotify Premium'
        );

        // Cinema (1-2 times a month)
        for ($i = 0; $i < rand(1, 2); $i++) {
            $day = $startOfMonth->copy()->addDays(rand(1, $endOfMonth->day));
            $brandChoice = ['VOX Cinemas', 'Reel Cinemas'][rand(0, 1)];
            $this->createTransaction(
                Brand::find($entertainmentBrands[$brandChoice]),
                rand(45, 85),
                $day,
                'Movie tickets'
            );
        }
    }

    private function generatePersonalCareTransactions(Category $personalCare, Carbon $startOfMonth): void
    {
        $personalCareBrands = $personalCare->brands()->pluck('id', 'name');

        // Gym (once a month, around 1st)
        $this->createTransaction(
            Brand::find($personalCareBrands['Fitness First']),
            299,
            $startOfMonth->copy()->addDays(rand(1, 5)),
            'Gym membership'
        );

        // Salon/Barber (once a month)
        $salonChoice = rand(0, 1) ? 'Gents Salon' : 'Ladies Salon';
        $this->createTransaction(
            Brand::find($personalCareBrands[$salonChoice]),
            $salonChoice === 'Gents Salon' ? rand(35, 70) : rand(150, 350),
            $startOfMonth->copy()->addDays(rand(10, 25)),
            'Haircut'
        );
    }

    private function generateHealthcareTransactions(Category $healthcare, Carbon $startOfMonth, int $monthsAgo): void
    {
        $healthcareBrands = $healthcare->brands()->pluck('id', 'name');

        // Pharmacy (1-3 times a month)
        for ($i = 0; $i < rand(1, 3); $i++) {
            $day = $startOfMonth->copy()->addDays(rand(1, $startOfMonth->daysInMonth));
            $brandChoice = ['Life Pharmacy', 'Aster Pharmacy', 'Boots Pharmacy'][rand(0, 2)];
            $this->createTransaction(
                Brand::find($healthcareBrands[$brandChoice]),
                rand(35, 150),
                $day,
                'Medicine and health products'
            );
        }

        // Health Insurance (quarterly, so only every 3 months)
        if ($monthsAgo % 3 === 0) {
            $this->createTransaction(
                Brand::find($healthcareBrands['Health Insurance']),
                1200,
                $startOfMonth->copy()->addDays(5),
                'Quarterly health insurance premium'
            );
        }
    }

    private function generateSavingsTransactions(Category $savings, Carbon $startOfMonth, int $monthsAgo): void
    {
        $savingsBrands = $savings->brands()->pluck('id', 'name');

        // Monthly emergency fund savings (around 5th of each month, after salary)
        $this->createTransaction(
            Brand::find($savingsBrands['Emergency Fund']),
            800,
            $startOfMonth->copy()->addDays(5),
            'Monthly emergency fund'
        );

        // Vacation fund (every month)
        $this->createTransaction(
            Brand::find($savingsBrands['Vacation Fund']),
            400,
            $startOfMonth->copy()->addDays(5),
            'Vacation savings'
        );

        // Home down payment (every 2 months)
        if ($monthsAgo % 2 === 0) {
            $this->createTransaction(
                Brand::find($savingsBrands['Home Down Payment']),
                1500,
                $startOfMonth->copy()->addDays(6),
                'Saving for home down payment'
            );
        }

        // Car fund (every 3 months)
        if ($monthsAgo % 3 === 0) {
            $this->createTransaction(
                Brand::find($savingsBrands['Car Fund']),
                1000,
                $startOfMonth->copy()->addDays(6),
                'Saving for new car'
            );
        }
    }

    private function generateInvestmentTransactions(Category $investment, Carbon $startOfMonth, int $monthsAgo): void
    {
        $investmentBrands = $investment->brands()->pluck('id', 'name');

        // Monthly stock investments - DFM (every month, smaller amounts)
        $this->createTransaction(
            Brand::find($investmentBrands['Stocks - DFM']),
            rand(400, 800),
            $startOfMonth->copy()->addDays(rand(7, 15)),
            'Dubai Financial Market stocks'
        );

        // NASDAQ stocks (every 2 months)
        if ($monthsAgo % 2 === 0) {
            $this->createTransaction(
                Brand::find($investmentBrands['Stocks - NASDAQ']),
                rand(800, 1500),
                $startOfMonth->copy()->addDays(rand(7, 15)),
                'US tech stocks investment'
            );
        }

        // Cryptocurrency (60% chance each month)
        if (rand(0, 10) > 4) {
            $this->createTransaction(
                Brand::find($investmentBrands['Cryptocurrency']),
                rand(200, 500),
                $startOfMonth->copy()->addDays(rand(5, 25)),
                'Crypto investment'
            );
        }

        // Mutual funds (quarterly)
        if ($monthsAgo % 3 === 0) {
            $this->createTransaction(
                Brand::find($investmentBrands['Mutual Funds']),
                rand(1500, 2500),
                $startOfMonth->copy()->addDays(rand(10, 20)),
                'Quarterly mutual fund contribution'
            );
        }

        // Gold investment (every 4 months)
        if ($monthsAgo % 4 === 0) {
            $this->createTransaction(
                Brand::find($investmentBrands['Gold Investment']),
                rand(1000, 2000),
                $startOfMonth->copy()->addDays(rand(10, 20)),
                'Gold purchase'
            );
        }

        // Real estate investment (every 6 months)
        if ($monthsAgo % 6 === 0) {
            $this->createTransaction(
                Brand::find($investmentBrands['Real Estate Investment']),
                rand(2500, 4000),
                $startOfMonth->copy()->addDays(rand(15, 25)),
                'Real estate investment fund'
            );
        }
    }

    private function generateSpecialTransactions(
        Category $income,
        Category $transportation,
        Category $shopping,
        Category $entertainment,
        Carbon $startOfMonth,
        int $monthsAgo
    ): void {
        $shoppingBrands = $shopping->brands()->pluck('id', 'name');
        $transportBrands = $transportation->brands()->pluck('id', 'name');
        $entertainmentBrands = $entertainment->brands()->pluck('id', 'name');

        // Random home items (40% chance each month)
        if (rand(0, 10) > 6) {
            $this->createTransaction(
                Brand::find($shoppingBrands['IKEA']),
                rand(200, 800),
                $startOfMonth->copy()->addDays(rand(10, 25)),
                'Home items'
            );
        }

        // Car service (every 6 months)
        if ($monthsAgo % 6 === 0) {
            $this->createTransaction(
                Brand::find($transportBrands['Car Service']),
                rand(750, 1200),
                $startOfMonth->copy()->addDays(rand(10, 20)),
                'Car maintenance and service'
            );
        }

        // Car insurance (annually)
        if ($monthsAgo % 12 === 0 && $monthsAgo > 0) {
            $this->createTransaction(
                Brand::find($transportBrands['Car Insurance']),
                rand(2500, 3500),
                $startOfMonth->copy()->addDays(rand(5, 15)),
                'Annual car insurance renewal'
            );
        }

        // Annual bonus (once a year around month 10-11, typically 1-2 months salary)
        if ($monthsAgo % 12 === 11 || $monthsAgo % 12 === 10) {
            $this->createTransaction(
                $income->brands()->where('name', 'Bonus')->first(),
                rand(20000, 35000),
                $startOfMonth->copy()->addDays(rand(15, 25)),
                'Annual performance bonus'
            );
        }

        // Quarterly freelance income (every 3-4 months, not always)
        if ($monthsAgo % 4 === 0 && rand(0, 10) > 5) {
            $this->createTransaction(
                $income->brands()->where('name', 'Freelance Income')->first(),
                rand(3000, 6000),
                $startOfMonth->copy()->addDays(rand(5, 20)),
                'Freelance project payment'
            );
        }

        // Theme park or special entertainment (2-3 times a year)
        if ($monthsAgo % 4 === 0 && rand(0, 2) > 0) {
            $entertainmentPlaces = ['IMG Worlds', 'Ski Dubai', 'Aquaventure', 'La Perle'];
            $place = $entertainmentPlaces[rand(0, count($entertainmentPlaces) - 1)];
            $this->createTransaction(
                Brand::find($entertainmentBrands[$place]),
                rand(250, 450),
                $startOfMonth->copy()->addDays(rand(15, 28)),
                'Special outing - ' . $place
            );
        }

        // Major shopping during sales (Dubai Shopping Festival - Jan/Feb, Dubai Summer Surprises - July/Aug)
        $month = $startOfMonth->month;
        if (in_array($month, [1, 2, 7, 8])) {
            $this->createTransaction(
                Brand::find($shoppingBrands['Dubai Mall']),
                rand(800, 2000),
                $startOfMonth->copy()->addDays(rand(10, 25)),
                'Shopping festival purchase'
            );
        }
    }

    private function createTransaction(Brand $brand, float $amount, Carbon $date, ?string $note = null): void
    {
        [$accountId, $direction] = $this->placement[$brand->id] ?? [null, Transaction::OUT];

        Transaction::create([
            'brand_id' => $brand->id,
            'amount' => $amount,
            'note' => $note,
            'created_at' => $date,
            'updated_at' => $date,
            'account_id' => $accountId,
            'direction' => $direction,
        ]);
    }
}
