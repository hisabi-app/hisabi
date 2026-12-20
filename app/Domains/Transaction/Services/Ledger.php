<?php

namespace App\Domains\Transaction\Services;

use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one place money is added up, so Home, Insights, budgets and the kiosk can't disagree.
 *
 * - Spending is EXPENSES only. SAVINGS and INVESTMENT are neither spending nor income.
 * - Net worth is income − expenses; cash also takes out savings and investment.
 * - A transaction's type comes from its brand's category, so a brand without a category counts in no type's total.
 * - Ranges are [from, to] with both ends included, applied to `transactions.created_at` as given:
 *   callers decide whether `to` is a moment, the end of a day, or a bare date.
 *
 * Everything is summed in SQL.
 */
class Ledger
{
    public const DAY = 'day';
    public const MONTH = 'month';

    /**
     * What each balance adds and takes away, by category type: net worth is income less spending (money saved or
     * invested is still yours), cash is also less what went to savings and investment. netWorth() and cash() add up the same.
     */
    public const BALANCES = [
        'net_worth' => [Category::INCOME => 1, Category::EXPENSES => -1],
        'cash' => [Category::INCOME => 1, Category::EXPENSES => -1, Category::SAVINGS => -1, Category::INVESTMENT => -1],
        'savings' => [Category::SAVINGS => 1],
        'investment' => [Category::INVESTMENT => 1],
    ];

    private const TYPE_SCOPES = [
        Category::EXPENSES => 'expenses',
        Category::INCOME => 'income',
        Category::SAVINGS => 'savings',
        Category::INVESTMENT => 'investment',
    ];

    /**
     * Transactions of one category type (Category::EXPENSES, INCOME, SAVINGS or INVESTMENT).
     */
    public function ofType(string $type): Builder
    {
        return Transaction::query()->{self::TYPE_SCOPES[$type]}();
    }

    /**
     * One brand's transactions, whether or not the brand has a category.
     */
    public function ofBrand(int $brandId): Builder
    {
        return Transaction::query()->where('transactions.brand_id', $brandId);
    }

    /**
     * Transactions whose brand is in one of the categories (ids, or a query selecting them), whatever their type.
     */
    public function inCategories($categoryIds): Builder
    {
        return Transaction::query()->whereHas('brand', fn (Builder $query) => $query->whereIn('category_id', $categoryIds));
    }

    /**
     * Transactions in a budget period: $start <= created_at < $end, so one at 00:00 on the day the next
     * period starts (every SMS without a time) counts in that next period only.
     */
    public function inPeriod(Builder $transactions, Carbon $start, Carbon $end): Builder
    {
        return $transactions->where('transactions.created_at', '>=', $start)->where('transactions.created_at', '<', $end);
    }

    /**
     * The total of one category type, all time or within [from, to].
     */
    public function total(string $type, ?array $range = null): float
    {
        return $this->sum($this->within($this->ofType($type), $range));
    }

    public function spending(?array $range = null): float
    {
        return $this->total(Category::EXPENSES, $range);
    }

    /**
     * Income − expenses up to and including $at (all time without it): what there is now.
     */
    public function netWorth(?Carbon $at = null): float
    {
        $upTo = fn (Builder $query) => $at ? $query->where('created_at', '<=', $at) : $query;

        return $this->sum($upTo($this->ofType(Category::INCOME))) - $this->sum($upTo($this->ofType(Category::EXPENSES)));
    }

    /**
     * Income − expenses within [from, to]: how much the range added to net worth, or took away.
     */
    public function netChange(array $range): float
    {
        return $this->total(Category::INCOME, $range) - $this->total(Category::EXPENSES, $range);
    }

    /**
     * All time: income − expenses − savings − investment, what's left as cash.
     */
    public function cash(): float
    {
        return $this->total(Category::INCOME)
            - ($this->total(Category::EXPENSES) + $this->total(Category::INVESTMENT) + $this->total(Category::SAVINGS));
    }

    /**
     * The total of any set of transactions.
     */
    public function sum(Builder $transactions): float
    {
        return (float) $transactions->sum('transactions.amount');
    }

    /**
     * Totals per day (Y-m-d) or month (Y-m), oldest first. Periods with nothing are left out.
     *
     * @return Collection<string, float>
     */
    public function totalsByPeriod(Builder $transactions, string $period): Collection
    {
        $key = $period === self::DAY ? 'DATE(transactions.created_at)' : self::dateFormat('%Y-%m', 'transactions.created_at');

        return $transactions
            ->selectRaw("{$key} as period, SUM(transactions.amount) as total")
            ->groupBy('period')
            ->orderBy('period')
            ->pluck('total', 'period')
            ->map(fn ($total) => (float) $total);
    }

    /**
     * Running total per day from $from to $to, one entry per day, rounded to cents.
     * $transactions narrows it (to a category, a brand, or income); spending without it.
     */
    public function runningDaily(Carbon $from, Carbon $to, ?Builder $transactions = null): array
    {
        $totals = $this->totalsByPeriod(
            ($transactions ?? $this->ofType(Category::EXPENSES))->whereBetween('created_at', [$from, $to]),
            self::DAY
        );

        $running = 0;
        $series = [];
        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
            $running += $totals[$day->format('Y-m-d')] ?? 0;
            $series[] = round($running, 2);
        }

        return $series;
    }

    /**
     * Per-brand totals (brand_id, total, count), biggest first. Add limits, havings or eager loads as needed.
     */
    public function byBrand(Builder $transactions): Builder
    {
        return $transactions
            ->selectRaw('transactions.brand_id, SUM(transactions.amount) as total, COUNT(*) as count')
            ->groupBy('transactions.brand_id')
            ->orderByDesc('total');
    }

    /**
     * Per-category totals of one type, biggest first, with what's needed to draw each category.
     *
     * @return Collection<int, array{id: int, name: string, color: ?string, icon: ?string, total: float, count: int}>
     */
    public function byCategory(string $type, ?array $range = null): Collection
    {
        $query = Transaction::query()
            ->join('brands', 'brands.id', '=', 'transactions.brand_id')
            ->join('categories', 'categories.id', '=', 'brands.category_id')
            ->where('categories.type', $type)
            ->groupBy('categories.id', 'categories.name', 'categories.color', 'categories.icon')
            ->selectRaw('categories.id, categories.name, categories.color, categories.icon, SUM(transactions.amount) as total, COUNT(*) as count')
            ->orderByDesc('total');

        return $this->within($query, $range)
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'name' => $row->name,
                'color' => $row->color,
                'icon' => $row->icon,
                'total' => (float) $row->total,
                'count' => (int) $row->count,
            ]);
    }

    /**
     * All-time totals per category, whatever the category's type: what each holds now.
     *
     * @return Collection<int, float> category id => total
     */
    public function totalsByCategory(array $categoryIds): Collection
    {
        if ($categoryIds === []) {
            return collect();
        }

        return Transaction::query()
            ->join('brands', 'brands.id', '=', 'transactions.brand_id')
            ->whereIn('brands.category_id', $categoryIds)
            ->selectRaw('brands.category_id, SUM(transactions.amount) as total')
            ->groupBy('brands.category_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->category_id => (float) $row->total]);
    }

    /**
     * Totals per category per day for transactions with $from <= created_at < $to, whatever the category's type.
     *
     * @return Collection<int, Collection<string, float>> category id => [Y-m-d => total]
     */
    public function dailyByCategory(array $categoryIds, Carbon $from, Carbon $to): Collection
    {
        return Transaction::query()
            ->join('brands', 'brands.id', '=', 'transactions.brand_id')
            ->whereIn('brands.category_id', $categoryIds)
            ->where('transactions.created_at', '>=', $from)
            ->where('transactions.created_at', '<', $to)
            ->selectRaw('brands.category_id, DATE(transactions.created_at) as day, SUM(transactions.amount) as total')
            ->groupBy('brands.category_id', 'day')
            ->toBase()
            ->get()
            ->groupBy('category_id')
            ->map(fn (Collection $rows) => $rows->mapWithKeys(fn ($row) => [$row->day => (float) $row->total]));
    }

    /**
     * A date column formatted the same way on MySQL and SQLite, e.g. '%Y-%m' for the month.
     */
    public static function dateFormat(string $format, string $column = 'created_at'): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return "strftime('{$format}', {$column})";
        }

        return "date_format({$column}, '{$format}')";
    }

    private function within(Builder $query, ?array $range): Builder
    {
        return $range ? $query->whereBetween('transactions.created_at', $range) : $query;
    }
}
