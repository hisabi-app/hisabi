<?php

namespace App\Domains\Budget\Services;

use App\Domains\Budget\Models\Budget;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Spatie\QueryBuilder\QueryBuilder;

class BudgetService
{
    // Daily and weekly budgets can have hundreds of windows in the range; keep the most recent ones.
    private const MAX_HISTORY_WINDOWS = 60;

    public function __construct(private readonly Ledger $ledger) {}

    public function getAll(): Collection
    {
        return QueryBuilder::for(Budget::class)
            ->allowedSorts(['id', 'name', 'amount', 'start_at'])
            ->get();
    }

    /**
     * Recurring budgets and custom budgets that haven't ended yet.
     */
    public function getCurrent(): Collection
    {
        $budgets = Budget::query()
            ->with('categories')
            ->where(fn ($query) => $query->where('reoccurrence', '!=', Budget::CUSTOM)->orWhere('end_at', '>', now()))
            ->orderBy('id')
            ->get();

        $this->preloadCurrentTotals($budgets);

        return $budgets;
    }

    /**
     * Works out what each budget has spent in its current window with a single query,
     * instead of one query per budget (this runs on every page for the sidebar counts).
     */
    private function preloadCurrentTotals(Collection $budgets): void
    {
        if ($budgets->isEmpty()) {
            return;
        }

        $windows = $budgets->mapWithKeys(fn (Budget $budget) => [$budget->id => $budget->currentWindow()]);
        $dailyTotals = $this->getDailyTotalsPerBudget($budgets, $windows->values());

        $budgets->each(function (Budget $budget) use ($windows, $dailyTotals) {
            [$startAt, $endAt] = $windows[$budget->id];
            $startDay = $startAt->format('Y-m-d');
            $endDay = $endAt->format('Y-m-d');

            $budget->preloadTotal((float) ($dailyTotals[$budget->id] ?? collect())
                ->filter(fn ($total, $day) => $day >= $startDay && $day < $endDay)
                ->sum());
        });
    }

    /**
     * Spending per window for every recurring budget, for windows starting between $from and $to,
     * compared with the budget's current amount.
     */
    public function getHistory(Carbon $from, Carbon $to): array
    {
        $budgets = Budget::where('reoccurrence', '!=', Budget::CUSTOM)
            ->with('categories')
            ->orderBy('id')
            ->get();

        $windows = $budgets->mapWithKeys(fn (Budget $budget) => [
            $budget->id => array_slice($budget->getWindowsStartingBetween($from, $to), -self::MAX_HISTORY_WINDOWS),
        ]);

        $dailyTotals = $this->getDailyTotalsPerBudget($budgets, $windows->flatten(1));

        return $budgets
            ->map(fn (Budget $budget) => [
                'id' => $budget->id,
                'name' => $budget->name,
                'reoccurrence' => $budget->reoccurrence,
                'period' => $budget->period,
                'amount' => (float) $budget->amount,
                'periods' => $this->getWindowsSpending($budget, $windows[$budget->id], $dailyTotals[$budget->id] ?? collect()),
            ])
            ->all();
    }

    /**
     * @param string|null $endAt The last day of a custom budget; recurring budgets don't end
     * @param int[] $categoryIds
     */
    public function create(string $name, float $amount, string $reoccurrence, string $startAt, ?string $endAt, array $categoryIds): Budget
    {
        $budget = Budget::create([
            'name' => $name,
            'amount' => $amount,
            'reoccurrence' => $reoccurrence,
            'period' => 1,
            'saving' => false,
            'start_at' => Carbon::parse($startAt)->startOfDay(),
            // end_at is the first day after the budget, like the end of a recurring window, so its last day counts in full
            'end_at' => $endAt !== null ? Carbon::parse($endAt)->addDay()->startOfDay() : null,
        ]);
        $budget->categories()->attach($categoryIds);

        return $budget;
    }

    /**
     * Changes only what's given: null leaves a field as it is. Days are stored as create() stores them; a budget
     * changed to a recurring period loses its end, and $endAt is a custom budget's last day.
     *
     * @param int[]|null $categoryIds Replaces the budget's categories when given
     */
    public function update(
        int $id,
        ?float $amount = null,
        ?string $name = null,
        ?string $reoccurrence = null,
        ?string $startAt = null,
        ?string $endAt = null,
        ?array $categoryIds = null,
    ): Budget {
        $budget = Budget::findOrFail($id);

        $budget->fill(array_filter([
            'name' => $name,
            'amount' => $amount,
            'reoccurrence' => $reoccurrence,
            'start_at' => $startAt !== null ? Carbon::parse($startAt)->startOfDay() : null,
            'end_at' => $endAt !== null ? Carbon::parse($endAt)->addDay()->startOfDay() : null,
        ], fn ($value) => $value !== null));

        if ($reoccurrence !== null && $reoccurrence !== Budget::CUSTOM) {
            $budget->end_at = null;
        }

        $budget->save();

        if ($categoryIds !== null) {
            $budget->categories()->sync($categoryIds);
        }

        return $budget;
    }

    public function delete(int $id): Budget
    {
        $budget = Budget::findOrFail($id);
        $budget->categories()->detach();
        $budget->delete();
        return $budget;
    }

    public function getFirstTransactionDate(): ?Carbon
    {
        $first = Transaction::min('created_at');

        return $first ? Carbon::parse($first) : null;
    }

    /**
     * Spending per budget per day, covering all the given windows, in a single query.
     * Windows start at the beginning of a day and span whole days, so daily totals add up to window totals.
     * The budgets' categories must be loaded.
     *
     * @return SupportCollection<int, SupportCollection<string, float>> budget id => [Y-m-d => total]
     */
    private function getDailyTotalsPerBudget(Collection $budgets, SupportCollection $windows): SupportCollection
    {
        if ($windows->isEmpty()) {
            return collect();
        }

        $byCategory = $this->ledger->dailyByCategory(
            $budgets->flatMap(fn (Budget $budget) => $budget->categories->modelKeys())->unique()->values()->all(),
            $windows->min(fn ($window) => $window[0]),
            $windows->max(fn ($window) => $window[1])
        );

        // A budget's day is the sum of its categories' days
        return $budgets->mapWithKeys(fn (Budget $budget) => [
            $budget->id => $budget->categories
                ->map(fn ($category) => $byCategory[$category->id] ?? collect())
                ->reduce(function (SupportCollection $days, SupportCollection $categoryDays) {
                    foreach ($categoryDays as $day => $total) {
                        $days[$day] = ($days[$day] ?? 0) + $total;
                    }

                    return $days;
                }, collect()),
        ])->toBase();
    }

    private function getWindowsSpending(Budget $budget, array $windows, SupportCollection $dailyTotals): array
    {
        return array_map(function (array $window) use ($budget, $dailyTotals) {
            [$startAt, $endAt] = $window;
            $startDay = $startAt->format('Y-m-d');
            $endDay = $endAt->format('Y-m-d');

            $spent = (float) $dailyTotals
                ->filter(fn ($total, $day) => $day >= $startDay && $day < $endDay)
                ->sum();

            return [
                'start_date' => $startDay,
                'end_date' => $endDay,
                'spent' => $spent,
                'percentage' => $budget->amount > 0 ? (int) round($spent / $budget->amount * 100) : 0,
                'is_current' => now()->lt($endAt),
            ];
        }, $windows);
    }
}
