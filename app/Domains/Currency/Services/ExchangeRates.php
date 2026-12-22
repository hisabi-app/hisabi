<?php

namespace App\Domains\Currency\Services;

use App\Domains\Currency\Jobs\FetchExchangeRates;
use App\Domains\Currency\Models\ExchangeRate;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What another currency is worth in the main currency (config('hisabi.currency')) on a day, and each transaction's
 * amount in it (transactions.base_amount, which every total adds up).
 *
 * - The main currency is 1. A currency pegged to the US dollar is exact against a main currency pegged too (PEGS).
 * - Any other reads the stored rate on or before the day (the nearest earlier), else the earliest after it, else
 *   none: an account in a currency with no rate at all is left out of net worth (never counted 1:1) and Needs you
 *   asks for one (no_rate), and its transactions' base_amount stays null until a rate arrives.
 * - Rates are fetched from Frankfurter by FetchExchangeRates, after the response (never while a page waits), when a
 *   day's rate is missing: today's when balances are read, a transaction's day when it's saved. A currency
 *   Frankfurter lacks needs a rate typed in Settings.
 *
 * One instance per request or queue job (a scoped binding): it reads the accounts' currencies once, and each rate once.
 */
class ExchangeRates
{
    // Per US dollar: these keep a fixed rate to it, so between two of them the rate is exact and never fetched
    public const PEGS = [
        'USD' => 1.0,
        'AED' => 3.6725,
        'SAR' => 3.75,
        'QAR' => 3.64,
        'BHD' => 0.376,
        'OMR' => 0.3845,
        'JOD' => 0.709,
    ];

    // Listed first among the options, after the main currency
    private const COMMON = ['USD', 'EUR', 'GBP'];

    // A day is asked for once an hour at most (a cache lock per day), so a service that's down isn't asked again and again
    private const FETCH_LOCK_MINUTES = 60;

    // Days one request asks about at most, the latest first; an older day reads the rate before it meanwhile
    private const FETCH_DAYS = 5;

    // Transactions written by one UPDATE
    private const CHUNK = 500;

    /** @var ?array<int, string> account id => its currency */
    private ?array $accounts = null;

    /** @var array<string, ?array{day: string, rate: float}> "USD|2026-12-01" => the stored rate that day reads */
    private array $stored = [];

    /** @var array<string, true> days asked for after this response */
    private array $fetching = [];

    public static function main(): string
    {
        return strtoupper((string) config('hisabi.currency'));
    }

    /**
     * What an account can be in: the main currency first, then the dollar, the euro and the pound, then the rest
     * (the pegged ones, Frankfurter's, and those that take a typed rate) by code.
     *
     * @return array<int, string>
     */
    public static function options(): array
    {
        $rest = array_unique([...array_keys(self::PEGS), ...config('hisabi.exchange_rates.fetched', []), ...config('hisabi.exchange_rates.typed', [])]);
        $rest = array_values(array_diff($rest, [self::main(), ...self::COMMON]));
        sort($rest);

        return array_values(array_unique([self::main(), ...self::COMMON, ...$rest]));
    }

    /**
     * The exact rate of a currency pegged to the dollar against a main currency pegged too (USD → AED is 3.6725),
     * or null when either floats.
     */
    public static function pegged(string $currency): ?float
    {
        $currency = strtoupper($currency);
        $main = self::main();

        return isset(self::PEGS[$currency], self::PEGS[$main]) ? self::PEGS[$main] / self::PEGS[$currency] : null;
    }

    /**
     * Whether Frankfurter gives this currency's rate against the main one: not the main currency, not pegged against
     * it, and on Frankfurter's list, as is the main currency unless it's pegged to the dollar.
     */
    public static function fetchable(string $currency): bool
    {
        $currency = strtoupper($currency);
        $main = self::main();
        $fetched = config('hisabi.exchange_rates.fetched', []);

        return $currency !== $main
            && self::pegged($currency) === null
            && in_array($currency, $fetched, true)
            && (isset(self::PEGS[$main]) || in_array($main, $fetched, true));
    }

    /**
     * One unit of $currency in the main currency on $day: 1 for the main currency, exact for a pegged one, else the
     * stored rate on or before the day, else the earliest after it, else null.
     */
    public function rate(string $currency, CarbonInterface|string $day): ?float
    {
        $currency = strtoupper($currency);

        if ($currency === self::main()) {
            return 1.0;
        }

        return self::pegged($currency) ?? $this->storedRate($currency, self::day($day))['rate'] ?? null;
    }

    /**
     * rate() for several currencies on one day, in one query (two when one has no rate on or before it), none when
     * each is the main currency or pegged. With $fetchMissing, a day without its own rate for a currency Frankfurter
     * has is asked for after the response.
     *
     * @param  iterable<int, string>  $currencies
     * @return array<string, ?float> currency => rate
     */
    public function ratesOn(iterable $currencies, CarbonInterface|string $day, bool $fetchMissing = false): array
    {
        $day = self::day($day);
        $rates = [];
        $read = [];

        foreach (collect($currencies)->map(fn ($currency) => strtoupper((string) $currency))->unique() as $currency) {
            if ($currency === self::main()) {
                $rates[$currency] = 1.0;
            } elseif (($peg = self::pegged($currency)) !== null) {
                $rates[$currency] = $peg;
            } elseif (array_key_exists("{$currency}|{$day}", $this->stored)) {
                $rates[$currency] = $this->stored["{$currency}|{$day}"]['rate'] ?? null;
            } else {
                $read[] = $currency;
            }
        }

        if ($read !== []) {
            $rows = $this->nearest($read, $day, true);
            $missing = array_values(array_diff($read, $rows->keys()->all()));
            $rows = $missing === [] ? $rows : $rows->union($this->nearest($missing, $day, false));

            foreach ($read as $currency) {
                $row = $rows->get($currency);
                $this->stored["{$currency}|{$day}"] = $row ? ['day' => substr((string) $row->day, 0, 10), 'rate' => (float) $row->rate] : null;
                $rates[$currency] = $row ? (float) $row->rate : null;
            }
        }

        if ($fetchMissing) {
            foreach (array_keys($rates) as $currency) {
                $this->fetchIfMissing($currency, $day);
            }
        }

        return $rates;
    }

    /**
     * A lookup of rate() for many days, from one read of every stored rate of the currencies (none when each is the
     * main currency or pegged): the month ends of net worth, a backfill.
     *
     * @param  iterable<int, string>  $currencies
     * @return Closure(string, string): ?float  (currency, 'Y-m-d') => rate
     */
    public function lookup(iterable $currencies): Closure
    {
        $read = collect($currencies)
            ->map(fn ($currency) => strtoupper((string) $currency))
            ->unique()
            ->reject(fn (string $currency) => $currency === self::main() || self::pegged($currency) !== null)
            ->values()
            ->all();

        $tables = $read === []
            ? collect()
            : DB::table('exchange_rates')->whereIn('currency', $read)->orderBy('day')->get(['currency', 'day', 'rate'])
                ->groupBy('currency')
                ->map(fn (Collection $rows) => [
                    $rows->map(fn ($row) => substr((string) $row->day, 0, 10))->values()->all(),
                    $rows->map(fn ($row) => (float) $row->rate)->values()->all(),
                ]);

        return function (string $currency, string $day) use ($tables): ?float {
            $currency = strtoupper($currency);

            if ($currency === self::main()) {
                return 1.0;
            }

            if (($peg = self::pegged($currency)) !== null) {
                return $peg;
            }

            [$days, $rates] = $tables->get($currency, [[], []]);

            if ($days === []) {
                return null;
            }

            // The last stored day on or before $day, else the first after it
            [$low, $high] = [0, count($days) - 1];
            $found = -1;
            while ($low <= $high) {
                $middle = intdiv($low + $high, 2);
                if ($days[$middle] <= $day) {
                    $found = $middle;
                    $low = $middle + 1;
                } else {
                    $high = $middle - 1;
                }
            }

            return $rates[max($found, 0)];
        };
    }

    /**
     * $amount in $currency (the main currency when null) on $day, in the main currency; null with no rate at all.
     */
    public function toMain(float $amount, ?string $currency, CarbonInterface|string $day): ?float
    {
        if ($currency === null || strtoupper($currency) === self::main()) {
            return self::money($amount);
        }

        $rate = $this->rate($currency, $day);

        return $rate === null ? null : self::money($amount * $rate);
    }

    /**
     * $amount in $from as it comes to in $to on $day (through the main currency); null when either has no rate.
     */
    public function convert(float $amount, string $from, string $to, CarbonInterface|string $day): ?float
    {
        if (strtoupper($from) === strtoupper($to)) {
            return self::money($amount);
        }

        $fromRate = $this->rate($from, $day);
        $toRate = $this->rate($to, $day);

        return $fromRate === null || ! $toRate ? null : self::money($amount * $fromRate / $toRate);
    }

    // Whether an account is in a currency other than the main one (read once per request)
    public function hasForeignAccounts(): bool
    {
        return collect($this->accounts())->contains(fn (string $currency) => $currency !== self::main());
    }

    // An account's currency (the main one for no account)
    public function currencyOf(?int $accountId): string
    {
        return $accountId === null ? self::main() : ($this->accounts()[$accountId] ?? self::main());
    }

    /**
     * What a transaction's amount comes to in the main currency, as it's about to be saved: the amount itself on no
     * account or one in the main currency, else at its day's rate (null with no rate at all). A day without its own
     * rate is asked for after the response, for a currency Frankfurter has.
     */
    public function baseAmountOf(Transaction $transaction): ?float
    {
        $currency = $this->currencyOf($transaction->account_id === null ? null : (int) $transaction->account_id);
        $day = self::day($transaction->created_at ?? Carbon::now());

        if ($currency !== self::main()) {
            $this->fetchIfMissing($currency, $day);
        }

        return $this->toMain((float) $transaction->amount, $currency, $day);
    }

    /**
     * Works base_amount out again for these transactions, after a write that skips model events moved them between
     * accounts (a bulk move, an undo). One UPDATE per 500 for an install with only the main currency.
     *
     * @param  array<int, int|string>  $ids
     */
    public function refresh(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $main = self::main();
        $foreign = $this->hasForeignAccounts();

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            // On no account or one in the main currency: the amount itself
            DB::table('transactions')
                ->whereIn('id', $chunk)
                ->where(fn ($query) => $query
                    ->whereNull('account_id')
                    ->orWhereIn('account_id', DB::table('accounts')->select('id')->where('currency', $main)))
                ->update(['base_amount' => DB::raw('amount')]);

            if ($foreign) {
                $this->writeBase(DB::table('transactions')
                    ->join('accounts', 'accounts.id', '=', 'transactions.account_id')
                    ->whereIn('transactions.id', $chunk)
                    ->where('accounts.currency', '!=', $main)
                    ->get(['transactions.id', 'transactions.amount', 'transactions.created_at', 'accounts.currency']));
            }
        }
    }

    /**
     * Fills base_amount where it's still null for the transactions on accounts in these currencies, now that they
     * have a rate. Returns how many it filled.
     *
     * @param  array<int, string>  $currencies
     */
    public function fillMissing(array $currencies): int
    {
        $filled = 0;

        DB::table('transactions')
            ->join('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->whereNull('transactions.base_amount')
            ->whereIn('accounts.currency', array_map('strtoupper', $currencies))
            ->select('transactions.id', 'transactions.amount', 'transactions.created_at', 'accounts.currency')
            ->chunkById(self::CHUNK, function (Collection $rows) use (&$filled) {
                $filled += $this->writeBase($rows);
            }, 'transactions.id', 'id');

        return $filled;
    }

    /**
     * fetch(), once an hour per day at most (a cache lock per day, taken here so every request that finds the day
     * missing can ask cheaply): a service that's down isn't asked again and again. What FetchExchangeRates runs.
     *
     * @return array<int, string>
     */
    public function fetchOnce(string $day): array
    {
        $day = self::day($day);

        return Cache::add("exchange-rates:fetch:{$day}", true, now()->addMinutes(self::FETCH_LOCK_MINUTES)) ? $this->fetch($day) : [];
    }

    /**
     * Asks Frankfurter for $day's rates of the currencies accounts use that it has and the day doesn't, stores them,
     * and fills the base amounts still waiting for one. Never throws: a failure is logged, without
     * amounts, and the rate before it keeps being used. Returns the currencies stored.
     *
     * @return array<int, string>
     */
    public function fetch(string $day): array
    {
        $day = self::day($day);
        $main = self::main();
        $currencies = collect($this->accounts())->unique()->filter(fn (string $currency) => self::fetchable($currency))->values()->all();

        // Only what the day doesn't have yet (a request that raced past the lock, or a typed rate)
        if ($currencies !== []) {
            $have = DB::table('exchange_rates')->where('day', $day)->whereIn('currency', $currencies)->pluck('currency')->map(fn ($currency) => strtoupper((string) $currency))->all();
            $currencies = array_values(array_diff($currencies, $have));
        }

        if ($currencies === []) {
            return [];
        }

        // Rates per dollar: the main currency's too, unless it's pegged; the dollar itself is 1
        $asked = array_values(array_diff(array_unique([...$currencies, ...(isset(self::PEGS[$main]) ? [] : [$main])]), ['USD']));

        try {
            $response = Http::timeout(5)
                ->retry(2, 500, throw: false)
                ->acceptJson()
                ->get(rtrim((string) config('hisabi.exchange_rates.url'), '/') . '/' . $day, ['from' => 'USD', 'to' => implode(',', $asked)]);
        } catch (Throwable $exception) {
            Log::warning('Exchange rates could not be fetched', ['day' => $day, 'currencies' => $currencies, 'error' => class_basename($exception)]);

            return [];
        }

        $perDollar = $response->successful() ? $response->json('rates') : null;

        if (! is_array($perDollar)) {
            Log::warning('Exchange rates could not be fetched', ['day' => $day, 'currencies' => $currencies, 'status' => $response->status()]);

            return [];
        }

        $of = fn (string $currency): ?float => match (true) {
            isset(self::PEGS[$currency]) => self::PEGS[$currency],
            is_numeric($perDollar[$currency] ?? null) && (float) $perDollar[$currency] > 0 => (float) $perDollar[$currency],
            default => null,
        };
        $mainPerDollar = $of($main);

        if ($mainPerDollar === null) {
            Log::warning('Exchange rates came back without the main currency', ['day' => $day, 'currency' => $main]);

            return [];
        }

        $now = now()->format('Y-m-d H:i:s');
        $rows = [];

        foreach ($currencies as $currency) {
            $perUnit = $of($currency);

            if ($perUnit !== null) {
                $rows[] = [
                    'day' => $day,
                    'currency' => $currency,
                    'rate' => round($mainPerDollar / $perUnit, 10),
                    'source' => ExchangeRate::FETCHED,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        // A rate typed for the day, or one fetched already, stays
        DB::table('exchange_rates')->insertOrIgnore($rows);
        $stored = array_column($rows, 'currency');
        $this->forgetRates();
        $this->fillMissing($stored);

        Log::info('Exchange rates fetched', ['day' => $day, 'currencies' => $stored]);

        return $stored;
    }

    /**
     * A rate typed in Settings for a currency Frankfurter lacks: one unit of it in the main currency, today. The
     * base amounts waiting for a rate are filled.
     */
    public function setTyped(string $currency, float $rate): ExchangeRate
    {
        $typed = ExchangeRate::query()->updateOrCreate(
            ['day' => Carbon::today()->toDateString(), 'currency' => strtoupper($currency)],
            ['rate' => $rate, 'source' => ExchangeRate::TYPED],
        );

        $this->forgetRates();
        $this->fillMissing([strtoupper($currency)]);

        return $typed;
    }

    /**
     * The latest typed rate of each currency that has one, by currency.
     *
     * @return array<int, array{currency: string, rate: float, day: string}>
     */
    public function typed(): array
    {
        return ExchangeRate::query()
            ->where('source', ExchangeRate::TYPED)
            ->orderBy('currency')
            ->orderByDesc('day')
            ->get(['currency', 'rate', 'day'])
            ->unique('currency')
            ->map(fn (ExchangeRate $rate) => ['currency' => $rate->currency, 'rate' => (float) $rate->rate, 'day' => substr((string) $rate->day, 0, 10)])
            ->values()
            ->all();
    }

    /**
     * Which of $currencies (every account's without them) have no rate at all (not the main one, not pegged, nothing
     * stored): their accounts are left out of net worth and their transactions out of the totals until one arrives.
     * No query when each is the main currency or pegged, one otherwise.
     *
     * @param  ?iterable<int, string>  $currencies
     * @return array<int, string>
     */
    public function withoutRate(?iterable $currencies = null): array
    {
        $floating = collect($currencies ?? $this->accounts())
            ->map(fn ($currency) => strtoupper((string) $currency))
            ->unique()
            ->reject(fn (string $currency) => $currency === self::main() || self::pegged($currency) !== null)
            ->values()
            ->all();

        if ($floating === []) {
            return [];
        }

        $rated = DB::table('exchange_rates')->whereIn('currency', $floating)->distinct()->pluck('currency')->map(fn ($currency) => strtoupper((string) $currency))->all();

        return array_values(array_diff($floating, $rated));
    }

    // Accounts were added, deleted or changed: their currencies are read again
    public function forgetAccounts(): void
    {
        $this->accounts = null;
    }

    public function forgetRates(): void
    {
        $this->stored = [];
    }

    /**
     * After this response, asks Frankfurter for $day's rate of $currency when it has it and no rate is stored for
     * that very day; a day ahead of today is asked for as today. Once per request per day here, once an hour per day
     * in all (fetchOnce()).
     */
    private function fetchIfMissing(string $currency, string $day): void
    {
        if (! self::fetchable($currency)) {
            return;
        }

        $day = min($day, Carbon::today()->toDateString());

        if (isset($this->fetching[$day]) || ($this->storedRate($currency, $day)['day'] ?? null) === $day) {
            return;
        }

        if (count($this->fetching) >= self::FETCH_DAYS) {
            return;
        }

        $this->fetching[$day] = true;
        FetchExchangeRates::dispatchAfterResponse($day);
    }

    /**
     * The stored rate a day reads for a currency: the one on or before it, else the earliest after it.
     *
     * @return ?array{day: string, rate: float}
     */
    private function storedRate(string $currency, string $day): ?array
    {
        $key = "{$currency}|{$day}";

        if (! array_key_exists($key, $this->stored)) {
            $row = DB::table('exchange_rates')->where('currency', $currency)->where('day', '<=', $day)->orderByDesc('day')->first(['day', 'rate'])
                ?? DB::table('exchange_rates')->where('currency', $currency)->where('day', '>', $day)->orderBy('day')->first(['day', 'rate']);

            $this->stored[$key] = $row ? ['day' => substr((string) $row->day, 0, 10), 'rate' => (float) $row->rate] : null;
        }

        return $this->stored[$key];
    }

    /**
     * Each currency's nearest stored rate to $day: the latest on or before it ($before), or the earliest after it.
     *
     * @param  array<int, string>  $currencies
     * @return Collection<string, object>
     */
    private function nearest(array $currencies, string $day, bool $before): Collection
    {
        return DB::table('exchange_rates as r')
            ->whereIn('r.currency', $currencies)
            ->where('r.day', $before ? '<=' : '>', $day)
            ->where('r.day', fn ($query) => $query
                ->selectRaw($before ? 'MAX(m.day)' : 'MIN(m.day)')
                ->from('exchange_rates as m')
                ->whereColumn('m.currency', 'r.currency')
                ->where('m.day', $before ? '<=' : '>', $day))
            ->get(['r.currency', 'r.day', 'r.rate'])
            ->keyBy(fn ($row) => strtoupper((string) $row->currency));
    }

    /**
     * Writes each row's base_amount (id, amount, created_at, currency) at its day's rate, in one UPDATE per 500.
     * Returns how many were written.
     */
    private function writeBase(Collection $rows): int
    {
        if ($rows->isEmpty()) {
            return 0;
        }

        $rate = $this->lookup($rows->pluck('currency')->all());
        $values = [];

        foreach ($rows as $row) {
            $dayRate = $rate((string) $row->currency, substr((string) $row->created_at, 0, 10));
            $values[(int) $row->id] = $dayRate === null ? null : self::money((float) $row->amount * $dayRate);
        }

        foreach (array_chunk($values, self::CHUNK, true) as $chunk) {
            // Each its own amount, in one UPDATE: numbers only, written as literals
            $case = 'CASE id ' . implode(' ', array_map(
                fn (int $id, ?float $value) => 'WHEN ' . $id . ' THEN ' . ($value === null ? 'NULL' : sprintf('%.3F', $value)),
                array_keys($chunk),
                $chunk,
            )) . ' END';

            DB::table('transactions')->whereIn('id', array_keys($chunk))->update(['base_amount' => DB::raw($case)]);
        }

        return count(array_filter($values, fn (?float $value) => $value !== null));
    }

    /**
     * @return array<int, string> account id => currency
     */
    private function accounts(): array
    {
        return $this->accounts ??= DB::table('accounts')->pluck('currency', 'id')
            ->mapWithKeys(fn ($currency, $id) => [(int) $id => strtoupper((string) $currency)])
            ->all();
    }

    private static function day(CarbonInterface|string $day): string
    {
        return $day instanceof CarbonInterface ? $day->format('Y-m-d') : substr($day, 0, 10);
    }

    // Rounded to the amounts' three places, with no negative zero
    private static function money(float $value): float
    {
        return round($value, 3) + 0.0;
    }
}
