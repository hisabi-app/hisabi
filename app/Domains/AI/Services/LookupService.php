<?php

namespace App\Domains\AI\Services;

use App\Domains\Account\Models\Account;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Budget\Models\Budget;
use App\Domains\Budget\Services\BudgetService;
use App\Domains\Home\Services\HomeService;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use App\Domains\Category\Models\Category;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The read-only lookups behind "Ask Claude" on the kiosk. Each one works out exact figures
 * (comparisons included), so Claude never has to do arithmetic.
 */
class LookupService
{
    // The kinds of money Claude can ask about, by the word it uses
    public const TYPES = [
        'expenses' => Category::EXPENSES,
        'income' => Category::INCOME,
        'savings' => Category::SAVINGS,
        'investment' => Category::INVESTMENT,
    ];

    // The balances Claude can ask about, as the Ledger defines them
    public const BALANCES = Ledger::BALANCES;

    public const STEPS = ['day', 'week', 'month'];

    // More points than a wall can read in one line
    public const MAX_POINTS = 36;

    // A balance's line runs over the last twelve months, this one included
    private const BALANCE_MONTHS = 12;

    public function __construct(
        private readonly Ledger $ledger,
        private readonly HomeService $homeService,
        private readonly BudgetService $budgetService
    ) {}

    /**
     * The total from $from to $to (both days in full) and the span before it. This month also gets
     * the running totals the kiosk's month chart draws, against the whole of last month. Savings and investment, with
     * no category or brand, also count the money moved into accounts of their kind (Ledger::putAside()).
     *
     * @return array{total: float, previous: float, comparison: ?array{difference: float, direction: string, label: string}, daily: array<int, float>, previous_daily: array<int, float>}
     */
    public function total(Carbon $from, Carbon $to, string $type, ?Category $category = null, ?Brand $brand = null): array
    {
        [$from, $to, $previousFrom, $previousTo, $label] = $this->withSpanBefore($from, $to);
        $transactions = fn () => $this->transactions($type, $category, $brand);
        $chart = $from->isSameDay(now()->startOfMonth());
        // Money put aside moved into an account of its kind counts too, for the type as a whole
        $kind = $category === null && $brand === null ? (Ledger::PUT_ASIDE[self::TYPES[$type]] ?? null) : null;
        $sum = fn (Carbon $start, Carbon $end) => $kind === null
            ? $this->ledger->sum($transactions()->whereBetween('transactions.created_at', [$start, $end]))
            : $this->ledger->putAside(self::TYPES[$type], [$start, $end]);
        $running = fn (Carbon $start, Carbon $end) => $kind === null
            ? $this->ledger->runningDaily($start, $end, $transactions())
            : $this->withMovedInto($this->ledger->runningDaily($start, $end, $transactions()), $kind, $start, $end);
        $total = round($sum($from, $to), 2);
        $previous = round($sum($previousFrom, $previousTo), 2);

        return [
            'total' => $total,
            'previous' => $previous,
            'comparison' => $this->comparison($total, $previous, $label),
            'daily' => $chart ? $running($from, $to) : [],
            'previous_daily' => $chart ? $running($previousFrom->copy()->startOfMonth(), $previousFrom->copy()->endOfMonth()) : [],
        ];
    }

    /**
     * A running total per day from $from (Ledger::runningDaily()) with the money moved into accounts of $kind added in,
     * running too.
     *
     * @param  array<int, float>  $series
     * @return array<int, float>
     */
    private function withMovedInto(array $series, string $kind, Carbon $from, Carbon $to): array
    {
        $moved = $this->ledger->movedIntoByDay($kind, $from->copy()->startOfDay(), $to);
        $running = 0.0;
        $day = $from->copy()->startOfDay();

        foreach ($series as $i => $total) {
            $running += $moved[$day->format('Y-m-d')] ?? 0;
            $series[$i] = round($total + $running, 2);
            $day->addDay();
        }

        return $series;
    }

    /**
     * How a total compares with the one before ("320 less than in October"), or null with nothing to compare with.
     *
     * @return array{difference: float, direction: string, label: string}|null
     */
    public function comparison(float $total, float $previous, string $label): ?array
    {
        if ($previous <= 0) {
            return null;
        }

        $difference = round(abs($total - $previous));

        return [
            'difference' => $difference,
            'direction' => $difference < 1 ? 'same' : ($total < $previous ? 'less' : 'more'),
            'label' => $label,
        ];
    }

    /**
     * A comparison in words, for Claude to read: "1,320 less than this time in October", "the same as in October".
     *
     * @param  array{difference: float, direction: string, label: string}|null  $comparison
     */
    public function describe(?array $comparison): ?string
    {
        if ($comparison === null) {
            return null;
        }

        return $comparison['direction'] === 'same'
            ? preg_replace('/^than /', 'the same as ', $comparison['label'])
            : number_format($comparison['difference']) . " {$comparison['direction']} {$comparison['label']}";
    }

    /**
     * Totals per day, week (from Monday) or month from $from to $to, the quiet ones as zero.
     *
     * @return array<int, array{label: string, start: string, end: string, value: float}>
     */
    public function trend(Carbon $from, Carbon $to, string $step, string $type, ?Category $category = null, ?Brand $brand = null): array
    {
        $daily = $this->ledger->totalsByPeriod(
            $this->transactions($type, $category, $brand)->whereBetween('transactions.created_at', [$from, $to]),
            Ledger::DAY
        );

        // With no category or brand, money moved into a savings/investment account counts too, so the points add up to total()'s putAside figure
        if ($category === null && $brand === null && ($kind = Ledger::PUT_ASIDE[self::TYPES[$type]] ?? null) !== null) {
            foreach ($this->ledger->movedIntoByDay($kind, $from->copy()->startOfDay(), $to) as $day => $amount) {
                $daily[$day] = ($daily[$day] ?? 0) + $amount;
            }
        }

        return array_map(fn (array $period) => [
            ...$period,
            'value' => round((float) $daily->filter(fn ($total, $day) => $day >= $period['start'] && $day <= $period['end'])->sum(), 2),
        ], $this->periods($from, $to, $step));
    }

    /**
     * How many points a trend from $from to $to would have, to refuse ones too long to draw.
     */
    public function countPeriods(Carbon $from, Carbon $to, string $step): int
    {
        return count($this->periods($from, $to, $step));
    }

    /**
     * What there is now (a balance like savings or net worth, or everything a category or brand ever added up to),
     * what it was when this month started, and where it stood at the end of each of the last twelve months.
     *
     * @return array{total: float, month_start: float, points: array<int, array{label: string, value: float}>, from: ?string}
     */
    public function balance(string $kind, ?Category $category = null, ?Brand $brand = null): array
    {
        $now = now();
        $monthStart = $now->copy()->startOfMonth();
        $from = $monthStart->copy()->subMonthsNoOverflow(self::BALANCE_MONTHS - 1);
        $signs = self::BALANCES[$kind] ?? self::BALANCES['net_worth'];

        // Once there are accounts, a balance is what they hold (the Ledger's account totals)
        if ($category === null && $brand === null && $this->ledger->hasAccounts()) {
            return $this->accountBalance(array_key_exists($kind, self::BALANCES) ? $kind : 'net_worth', $from, $now, $monthStart);
        }

        // A category or brand adds up as it is; a balance adds and takes away by kind of money
        $parts = match (true) {
            // With a category too, the brand counts only while it's in that category, same as transactions()
            $brand !== null && $category !== null => [[fn () => $this->ledger->ofBrand($brand->id)->whereHas('brand', fn (Builder $query) => $query->where('category_id', $category->id)), 1]],
            // Only while the brand has a category, as a balance has always counted it
            $brand !== null => [[fn () => $this->ledger->ofBrand($brand->id)->whereHas('brand.category'), 1]],
            $category !== null => [[fn () => $this->ledger->inCategories([$category->id]), 1]],
            default => array_map(fn (string $type, int $sign) => [fn () => $this->ledger->ofType($type), $sign], array_keys($signs), $signs),
        };

        $opening = 0.0;
        $days = collect();

        foreach ($parts as [$transactions, $sign]) {
            $opening += $sign * $this->ledger->sum($transactions()->where('transactions.created_at', '<', $from));
            $days = $days->merge(
                $this->ledger->totalsByPeriod($transactions()->whereBetween('transactions.created_at', [$from, $now]), Ledger::DAY)
                    ->map(fn (float $total, string $day) => ['day' => $day, 'amount' => $sign * $total])
                    ->values()
            );
        }

        $until = fn (string $day) => round($opening + $days->filter(fn (array $row) => $row['day'] <= $day)->sum('amount'), 2);
        $points = array_map(
            fn (array $period) => ['label' => $period['label'], 'value' => $until($period['end'])],
            $this->periods($from, $now, 'month')
        );

        return [
            'total' => $until($now->format('Y-m-d')),
            'month_start' => $until($monthStart->copy()->subDay()->format('Y-m-d')),
            'points' => $points,
            // Only a plain balance is the category formula; a category or brand just adds up its own transactions
            'from' => $category === null && $brand === null ? 'categories' : null,
        ];
    }

    /**
     * One account's balance as the screen shows it (held, or owed for a card or a loan), in its own currency: now, at
     * the end of last month, and at the end of each of the last twelve months, this one's being now. Read from the
     * Ledger's series, two or three queries.
     *
     * @return array{total: float, month_start: float, points: array<int, array{label: string, value: float}>, from: string}
     */
    public function accountBalanceOf(Account $account): array
    {
        $now = now();
        $monthStart = $now->copy()->startOfMonth();

        return $this->atMonthEnds(
            $monthStart->copy()->subMonthsNoOverflow(self::BALANCE_MONTHS - 1),
            $now,
            $monthStart,
            fn (array $days) => array_map(fn (float $value) => $account->toShown($value), $this->ledger->series([$account], $days)[$account->id]),
            'account'
        );
    }

    /**
     * balance() from the accounts: now, at the end of last month, and at the end of each month, this one's being now.
     *
     * @return array{total: float, month_start: float, points: array<int, array{label: string, value: float}>, from: string}
     */
    private function accountBalance(string $kind, Carbon $from, Carbon $now, Carbon $monthStart): array
    {
        return $this->atMonthEnds($from, $now, $monthStart, fn (array $days) => $this->ledger->accountTotals($kind, $days), 'accounts');
    }

    /**
     * A balance at the end of each month from $from on, at the end of last month, and now, from $values, which
     * gives one value per day it's given ('Y-m-d', oldest first, null for now).
     *
     * @param  callable(array<int, ?string>): array<int, float>  $values
     * @return array{total: float, month_start: float, points: array<int, array{label: string, value: float}>, from: string}
     */
    private function atMonthEnds(Carbon $from, Carbon $now, Carbon $monthStart, callable $values, string $source): array
    {
        $periods = $this->periods($from, $now, 'month');
        $lastMonthEnd = $monthStart->copy()->subDay()->format('Y-m-d');
        $days = collect($periods)->slice(0, -1)->pluck('end')->push($lastMonthEnd)->unique()->sort()->values()->push(null)->all();
        $totals = array_combine(array_map(fn (?string $day) => $day ?? 'now', $days), $values($days));
        $last = count($periods) - 1;

        return [
            'total' => round($totals['now'], 2),
            'month_start' => round($totals[$lastMonthEnd], 2),
            'points' => array_map(fn (array $period, int $i) => [
                'label' => $period['label'],
                'value' => round($i === $last ? $totals['now'] : $totals[$period['end']], 2),
            ], $periods, array_keys($periods)),
            'from' => $source,
        ];
    }

    /**
     * Totals per category or per brand from $from to $to, biggest first.
     *
     * @return Collection<int, array{name: string, total: float, count: int, color: ?string, icon: ?string}>
     */
    public function breakdown(Carbon $from, Carbon $to, string $by, string $type, ?Category $category, int $limit): Collection
    {
        if ($by !== 'brand') {
            // One category's row (whatever kind of money was asked), or every category of the kind
            $rows = $category
                ? $this->ledger->byCategory($category->type, [$from, $to])->where('id', $category->id)
                : $this->ledger->byCategory(self::TYPES[$type], [$from, $to]);

            return $rows->take($limit)->values()->map(fn (array $row) => [
                'name' => $row['name'],
                'total' => round($row['total'], 2),
                'count' => $row['count'],
                'color' => $row['color'],
                'icon' => $row['icon'],
            ]);
        }

        // Brands with a category only: those in the category asked about, or of the kind of money
        $transactions = $category ? $this->ledger->inCategories([$category->id]) : $this->ledger->ofType(self::TYPES[$type]);

        return $this->ledger->byBrand($transactions->whereBetween('transactions.created_at', [$from, $to]))
            ->limit($limit)
            ->with('brand.category')
            ->get()
            ->map(fn (Transaction $row) => [
                'name' => $row->brand?->name,
                'total' => round((float) $row->total, 2),
                'count' => (int) $row->count,
                'color' => $row->brand?->category?->color,
                'icon' => $row->brand?->category?->icon,
            ]);
    }

    /**
     * The latest or largest transactions from $from to $to, with how many there were in all; only those on
     * $account when it's given ('none' for those on no account).
     *
     * @return array{count: int, total: float, rows: Collection<int, array{id: int, brand: ?string, amount: float, date: string, color: ?string, icon: ?string, account: ?string, direction: string}>}
     */
    public function transactionList(Carbon $from, Carbon $to, string $type, ?Category $category, ?Brand $brand, string $sort, int $limit, Account|string|null $account = null): array
    {
        $query = $this->transactions($type, $category, $brand)
            ->whereBetween('created_at', [$from, $to])
            ->when($account !== null, fn (Builder $query) => $account instanceof Account
                ? $query->where('transactions.account_id', $account->id)
                : $query->whereNull('transactions.account_id'));

        $rows = (clone $query)
            ->with(['brand.category', 'account'])
            // The largest in the main currency, whatever each account's currency
            ->orderByDesc($sort === 'largest' ? 'base_amount' : 'created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Transaction $transaction) => [
                'id' => $transaction->id,
                'brand' => $transaction->brand?->name,
                // In the main currency, like the total (an account's own currency only while it has no rate at all)
                'amount' => (float) ($transaction->base_amount ?? $transaction->amount),
                'date' => $transaction->created_at->format('Y-m-d'),
                'color' => $transaction->brand?->category?->color,
                'icon' => $transaction->brand?->category?->icon,
                // The account's name only, never its numbers
                'account' => $transaction->account?->name,
                'direction' => $transaction->direction,
                // Said only when amount above fell back to the account's own currency, with no rate to convert it
                'currency' => $transaction->base_amount === null ? $transaction->account?->currency : null,
            ]);

        return [
            'count' => (clone $query)->count(),
            'total' => round($this->ledger->sum(clone $query), 2),
            'rows' => $rows,
        ];
    }

    /**
     * Current budgets, or the ones whose name matches.
     *
     * @return EloquentCollection<int, Budget>
     */
    public function budgets(?string $name = null): EloquentCollection
    {
        $budgets = $this->budgetService->getCurrent();
        $needle = Str::lower(trim((string) $name));

        if ($needle === '') {
            return $budgets;
        }

        return $budgets
            ->filter(fn (Budget $budget) => str_contains(Str::lower($budget->name), $needle) || str_contains($needle, Str::lower($budget->name)))
            ->values();
    }

    /**
     * The category meant by $name, or the closest names when it isn't clear. $categories, when given, are
     * every category, read once by a caller that looks up many names.
     *
     * @param  ?Collection<int, Category>  $categories
     * @return array{0: ?Category, 1: array<int, string>}
     */
    public function findCategory(string $name, ?Collection $categories = null): array
    {
        return $this->closest($name, $categories ?? Category::query()->get());
    }

    /**
     * The account meant by $name (closed ones too), or the closest names when it isn't clear; an id (digits only)
     * finds that account first.
     *
     * $accounts, when given, are every account (oldest first), read once by a caller that looks up many names.
     *
     * @param  ?Collection<int, Account>  $accounts
     * @return array{0: ?Account, 1: array<int, string>}
     */
    public function findAccount(string $name, ?Collection $accounts = null): array
    {
        $accounts ??= Account::query()->orderBy('id')->get();
        $trimmed = trim($name);

        if (ctype_digit($trimmed) && $account = $accounts->firstWhere('id', (int) $trimmed)) {
            return [$account, []];
        }

        return $this->closest($trimmed, $accounts);
    }

    /**
     * The budget meant by $name, current or ended, or the closest names when it isn't clear.
     *
     * @return array{0: ?Budget, 1: array<int, string>}
     */
    public function findBudget(string $name): array
    {
        return $this->closest($name, Budget::query()->orderBy('id')->get());
    }

    /**
     * The brand meant by $name, or the closest names when it isn't clear. With a category given, its
     * own brands are tried first by exact name or alias, so "Others" in Transport picks Transport's
     * own catch-all rather than whichever "Others" is oldest; otherwise a brand name or alias inside
     * what was said wins, as it does for an SMS merchant ("Carrefour Mall of the Emirates").
     *
     * @return array{0: ?Brand, 1: array<int, string>}
     */
    public function findBrand(string $name, ?Category $category = null): array
    {
        if ($category && $brand = $this->findBrandInCategory($name, $category)) {
            return [$brand, []];
        }

        if ($brand = app(BrandMatcher::class)->match($name)) {
            return [$brand, []];
        }

        return $this->closest($name, Brand::query()->has('transactions')->get());
    }

    /**
     * An exact, case-insensitive name or alias match among one category's own brands.
     */
    private function findBrandInCategory(string $name, Category $category): ?Brand
    {
        $needle = Str::lower(trim($name));

        return Brand::query()->where('category_id', $category->id)->get()
            ->first(fn (Brand $brand) => Str::lower($brand->name) === $needle
                || collect($brand->aliases ?? [])->contains(fn ($alias) => Str::lower((string) $alias) === $needle));
    }

    /**
     * Category names by type, for Claude to pass back exactly.
     *
     * @return array<string, array<int, string>>
     */
    public function categoryNames(): array
    {
        $byType = Category::query()->orderBy('name')->get(['name', 'type'])->groupBy('type');

        return collect(self::TYPES)
            ->map(fn (string $type) => $byType->get($type, collect())->pluck('name')->all())
            ->filter()
            ->all();
    }

    /**
     * Transactions of one kind; a category or brand brings its own kind with it.
     */
    private function transactions(string $type, ?Category $category, ?Brand $brand): Builder
    {
        if ($brand) {
            // With a category too, the brand counts only while it's in that category
            return $category
                ? $this->ledger->ofBrand($brand->id)->whereHas('brand', fn (Builder $query) => $query->where('category_id', $category->id))
                : $this->ledger->ofBrand($brand->id);
        }

        return $category ? $this->ledger->inCategories([$category->id]) : $this->ledger->ofType(self::TYPES[$type]);
    }

    /**
     * The days, weeks (from Monday) or months from $from to $to, each with a short label for the chart:
     * "17" for a day (with the month on the first and on the 1st), "3 Nov" for a week, "Nov" for a month
     * (the card's label carries the years).
     *
     * @return array<int, array{label: string, start: string, end: string}>
     */
    private function periods(Carbon $from, Carbon $to, string $step): array
    {
        $cursor = match ($step) {
            'day' => $from->copy()->startOfDay(),
            'week' => $from->copy()->startOfWeek(Carbon::MONDAY),
            default => $from->copy()->startOfMonth(),
        };
        $periods = [];

        while ($cursor->lte($to) && count($periods) <= self::MAX_POINTS) {
            $end = match ($step) {
                'day' => $cursor->copy()->endOfDay(),
                'week' => $cursor->copy()->endOfWeek(Carbon::SUNDAY),
                default => $cursor->copy()->endOfMonth(),
            };
            $first = $periods === [];

            $periods[] = [
                'label' => match ($step) {
                    'day' => $first || $cursor->day === 1 ? $cursor->format('j M') : $cursor->format('j'),
                    'week' => $cursor->max($from)->format('j M'),
                    default => $cursor->format('M'),
                },
                'start' => $cursor->max($from)->format('Y-m-d'),
                'end' => $end->min($to)->format('Y-m-d'),
            ];

            $cursor = match ($step) {
                'day' => $cursor->addDay(),
                'week' => $cursor->addWeek(),
                default => $cursor->addMonthNoOverflow(),
            };
        }

        return $periods;
    }

    /**
     * What a span is compared with: this month so far with the same point last month (as the kiosk does),
     * whole months with as many months before, anything else with as many days just before.
     *
     * @return array{Carbon, Carbon, Carbon, Carbon, string}
     */
    private function withSpanBefore(Carbon $from, Carbon $to): array
    {
        $now = now();

        if ($from->isSameDay($now->copy()->startOfMonth()) && $to->isSameDay($now)) {
            [$previousFrom, $previousTo] = $this->homeService->sameTimeLastMonth($now);

            return [$from, $now, $previousFrom, $previousTo, 'than this time in ' . $previousFrom->format('F')];
        }

        if ($from->day === 1 && $to->isSameDay($to->copy()->endOfMonth())) {
            $months = ($to->year - $from->year) * 12 + $to->month - $from->month + 1;
            $previousFrom = $from->copy()->subMonthsNoOverflow($months);

            return [
                $from, $to, $previousFrom, $from->copy()->subDay()->endOfDay(),
                $months === 1 ? 'than in ' . $previousFrom->format('F') : "than the {$months} months before",
            ];
        }

        $days = (int) round($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay())) + 1;
        $label = match ($days) {
            1 => 'than the day before',
            7 => 'than the week before',
            default => "than the {$days} days before",
        };

        return [$from, $to, $from->copy()->subDays($days), $from->copy()->subDay()->endOfDay(), $label];
    }

    /**
     * An exact name, else the only name that contains what was said (or is contained in it),
     * else a small slip ("carefour"), else the nearest names to offer back.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     * @param  Collection<int, TModel>  $candidates
     * @return array{0: ?TModel, 1: array<int, string>}
     */
    private function closest(string $name, Collection $candidates): array
    {
        $needle = Str::lower(trim($name));
        $lower = fn ($candidate) => Str::lower($candidate->name);

        if ($exact = $candidates->first(fn ($candidate) => $lower($candidate) === $needle)) {
            return [$exact, []];
        }

        $containing = $candidates->filter(fn ($candidate) => str_contains($lower($candidate), $needle) || str_contains($needle, $lower($candidate)));

        if ($containing->count() === 1) {
            return [$containing->first(), []];
        }

        if ($containing->isNotEmpty()) {
            return [null, $containing->pluck('name')->take(5)->values()->all()];
        }

        $nearest = $candidates->sortBy(fn ($candidate) => levenshtein($needle, $lower($candidate)))->take(3)->values();
        $best = $nearest->first();

        if ($best && levenshtein($needle, $lower($best)) <= max(1, intdiv(mb_strlen($needle), 5))) {
            return [$best, []];
        }

        return [null, $nearest->pluck('name')->all()];
    }
}
