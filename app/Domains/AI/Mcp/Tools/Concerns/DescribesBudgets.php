<?php

namespace App\Domains\AI\Mcp\Tools\Concerns;

use App\Domains\Budget\Models\Budget;
use Illuminate\Support\Collection;

/**
 * One budget the way the budget tools answer with it, reading (budgets) or changing (create_budget and the rest).
 */
trait DescribesBudgets
{
    /**
     * A budget as the app shows it, in its current period: status in words ("Over by 310", "Ahead of pace"),
     * never a code. Load the categories first, for a list.
     *
     * @return array<string, mixed>
     */
    protected static function budgetRow(Budget $budget): array
    {
        $spent = round((float) $budget->total_transactions_amount, 2);
        $remaining = round((float) $budget->amount - $spent, 2);
        [$start, $end] = $budget->currentWindow();

        $status = match ($budget->status()) {
            'over' => ($budget->is_saving ? 'Goal passed by ' : 'Over by ') . number_format(-$remaining),
            'used' => $budget->is_saving ? 'Goal reached' : 'Fully used',
            'ahead' => 'Ahead of pace',
            default => 'On track',
        };

        return [
            'id' => $budget->id,
            'name' => $budget->name,
            // monthly, weekly, yearly or custom (daily for an older budget)
            'period' => strtolower($budget->reoccurrence),
            'limit' => (float) $budget->amount,
            $budget->is_saving ? 'saved' : 'spent' => $spent,
            'remaining' => $remaining,
            'status' => $status,
            'from' => $start->format('Y-m-d'),
            // The window ends where the next one starts
            'to' => $end->copy()->subDay()->format('Y-m-d'),
            'categories' => self::categoryNames($budget)->all(),
        ];
    }

    // The categories a budget counts, by name: "Dining and Groceries"
    protected static function categoryList(Budget $budget): string
    {
        return self::categoryNames($budget)->join(', ', ' and ');
    }

    /**
     * @return Collection<int, string>
     */
    private static function categoryNames(Budget $budget): Collection
    {
        return $budget->categories->pluck('name')->sort(SORT_NATURAL | SORT_FLAG_CASE)->values();
    }
}
