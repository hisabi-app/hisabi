<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Concerns\DescribesBudgets;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\LookupService;
use App\Domains\Budget\Models\Budget;
use App\Domains\Budget\Services\BudgetService;
use App\Domains\Category\Models\Category;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/**
 * What the Plan tools (create_budget, update_budget, delete_budget) share: the rules the app's budget form
 * follows, budgets and categories named in plain words, and a budget said in a few words ("the Groceries
 * budget, 1,500.00 a month"). Writes go through BudgetService, as the app's own do.
 */
abstract class BudgetTool extends WriteTool
{
    use DescribesBudgets;

    // The periods the app's budget form offers, by the word the tools use
    public const PERIODS = [
        'monthly' => Budget::MONTHLY,
        'weekly' => Budget::WEEKLY,
        'yearly' => Budget::YEARLY,
        'custom' => Budget::CUSTOM,
    ];

    // budgets.amount is decimal(8,2): more would fail to save, and a third decimal would be rounded away
    public const MAX_AMOUNT = 999999.99;

    protected const AMOUNT_RULES = ['numeric', 'gt:0', 'max:' . self::MAX_AMOUNT, 'decimal:0,2'];

    private const UNITS = [Budget::DAILY => 'day', Budget::WEEKLY => 'week', Budget::MONTHLY => 'month', Budget::YEARLY => 'year'];

    public function __construct(ChangeLog $changes, protected readonly BudgetService $budgets)
    {
        parent::__construct($changes);
    }

    /**
     * The errors for the fields the budget tools share, in words an AI app can act on.
     *
     * @return array<string, string>
     */
    protected static function messages(): array
    {
        $date = 'Dates must be YYYY-MM-DD, like 2026-01-31.';
        $periods = 'The period is monthly, weekly, yearly or custom.';
        $categories = 'Give the categories it counts as a list of names, like ["Groceries"]; list_categories gives them.';

        return [
            'id.integer' => 'The id is a whole number, from budgets.',
            'id.min' => 'The id is a whole number, from budgets.',
            'budget.string' => 'Give the budget\'s name, or its id from budgets.',
            'budget.max' => 'The budget name is too long; 255 characters at most.',
            'name.required' => 'Give the budget a name, like "Groceries".',
            'name.string' => 'The name is text, like "Groceries".',
            'name.max' => 'The name is too long; 255 characters at most.',
            'amount.required' => 'Give the amount, a positive number like 1500.',
            'amount.numeric' => 'The amount is a positive number, like 1500.',
            'amount.gt' => 'The amount is a positive number, like 1500.',
            'amount.max' => 'The amount is too large; ' . number_format(self::MAX_AMOUNT, 2) . ' at most.',
            'amount.decimal' => 'The amount has at most two decimals, like 1500.50.',
            'period.required' => $periods,
            'period.string' => $periods,
            'period.in' => $periods,
            'start.required' => 'Give the first day, start, YYYY-MM-DD, in the owner\'s local calendar.',
            'start.string' => $date,
            'start.date_format' => $date,
            'end.required' => 'A custom budget needs its last day, end, YYYY-MM-DD.',
            'end.string' => $date,
            'end.date_format' => $date,
            'end.after_or_equal' => 'The last day, end, can\'t be before the first, start.',
            'categories.required' => $categories,
            'categories.array' => $categories,
            'categories.list' => $categories,
            'categories.min' => 'A budget counts at least one category.',
            'categories.*.required' => 'A category name is empty.',
            'categories.*.string' => 'Each category is a name, like "Groceries".',
            'categories.*.max' => 'A category name is too long; 255 characters at most.',
        ];
    }

    /**
     * The budget given by id, or else named in plain words (current or ended), refused with the closest
     * names when it isn't clear, or with the ids when several budgets share the name.
     */
    protected function budgetFrom(Request $request): Budget
    {
        $request->validate([
            'id' => ['nullable', 'integer', 'min:1'],
            'budget' => ['nullable', 'string', 'max:255'],
        ], self::messages());

        if (filled($request->get('id'))) {
            $id = (int) $request->get('id');

            return Budget::query()->with('categories')->find($id)
                ?? throw ValidationException::withMessages(['id' => "No budget has id {$id}. budgets gives the ids."]);
        }

        $name = trim((string) $request->get('budget'));

        if ($name === '') {
            throw ValidationException::withMessages(['budget' => 'Give the budget\'s name, or its id from budgets.']);
        }

        $same = Budget::query()->orderBy('id')->get(['id', 'name'])
            ->filter(fn (Budget $budget) => Str::lower(trim($budget->name)) === Str::lower($name));

        if ($same->count() > 1) {
            throw ValidationException::withMessages([
                'budget' => "{$same->count()} budgets are named {$same->first()->name} (ids " . $same->pluck('id')->join(', ', ' and ') . '); give the id.',
            ]);
        }

        [$budget, $closest] = app(LookupService::class)->findBudget($name);

        return $budget?->load('categories') ?? $this->notFound('budget', $name, $closest);
    }

    /**
     * The categories named in plain words, as ids, each refused with the closest names when it isn't clear.
     * A spending budget counts expense categories only, the ones the app's form offers; a saving goal
     * (which only an older budget can be: the app makes none) keeps the app's lack of a rule.
     *
     * @param  array<int, string>  $names
     * @return array<int, int>
     */
    protected function categoryIds(array $names, bool $saving = false): array
    {
        $categories = collect($names)->map(fn (string $name) => $this->categoryNamed(trim($name), 'categories'));

        foreach ($categories as $category) {
            if (! $saving && $category->type !== Category::EXPENSES) {
                $type = array_search($category->type, LookupService::TYPES, true) ?: 'other';
                $article = in_array($type[0], ['a', 'e', 'i', 'o', 'u'], true) ? 'an' : 'a';

                throw ValidationException::withMessages([
                    'categories' => "{$category->name} is {$article} {$type} category. A budget counts spending, so give expense categories; list_categories gives them.",
                ]);
            }
        }

        if (($twice = $categories->duplicates('id'))->isNotEmpty()) {
            throw ValidationException::withMessages([
                'categories' => $categories->firstWhere('id', $twice->first())->name . ' is given twice; give each category once.',
            ]);
        }

        return $categories->map(fn (Category $category) => (int) $category->id)->all();
    }

    /**
     * The app's form only ever sends the 1st of the month, this week's Monday, or 1 January (getPeriodStart()
     * in budgets.ts): a monthly budget from the 29th-31st, or a yearly one from 29 Feb, steps onto the wrong
     * days most periods (CarbonPeriod in Budget::getCurrentWindowStartAndEndDates() doesn't keep a month-end
     * anchor pinned the way stepBack() does). Checked whenever the resulting period is monthly or yearly and
     * a start day is in play: one newly given, or - an update that only re-asserts the period - the day the
     * budget already has.
     */
    protected function checkStartDay(string $period, ?string $start): void
    {
        if ($start === null || ! in_array($period, ['monthly', 'yearly'], true)) {
            return;
        }

        $date = Carbon::createFromFormat('Y-m-d', $start);

        if ($period === 'monthly' && $date->day > 28) {
            throw ValidationException::withMessages(['start' => 'A monthly budget repeats from a day between the 1st and the 28th; Hisabi\'s form uses the 1st.']);
        }

        if ($period === 'yearly' && $date->month === 2 && $date->day === 29) {
            throw ValidationException::withMessages(['start' => 'A yearly budget can\'t repeat from 29 February; Hisabi\'s form uses 1 January.']);
        }
    }

    // "the Groceries budget" (or "the Holiday budget" for one already called that)
    protected function budgetName(Budget $budget): string
    {
        return Str::endsWith(Str::lower($budget->name), 'budget') ? "the {$budget->name}" : "the {$budget->name} budget";
    }

    // "1,500.00 a month", "300.00 a week", "3,000.00 from 2 Jan to 16 Jan"
    protected function perPeriod(Budget $budget): string
    {
        $amount = $this->money($budget->amount);

        if ($budget->reoccurrence === Budget::CUSTOM) {
            return "{$amount} from " . $this->shortDay($budget->start_at)
                // end_at is the first day after a custom budget
                . ($budget->end_at ? ' to ' . $this->shortDay($budget->end_at->copy()->subDay()) : '');
        }

        $unit = self::UNITS[$budget->reoccurrence] ?? 'period';
        $every = (int) $budget->period;

        return $every > 1 ? "{$amount} every {$every} {$unit}s" : "{$amount} a {$unit}";
    }

    // What a delete would take, for the person to agree to: "the Groceries budget, 1,500.00 a month, counting Dining and Groceries"
    protected function describeBudget(Budget $budget): string
    {
        $categories = self::categoryList($budget);

        return $this->budgetName($budget) . ', ' . $this->perPeriod($budget) . ($categories !== '' ? ", counting {$categories}" : '');
    }

    /**
     * The budget's budget_category rows, whole and keyed by id: what undo needs to take them away or put them back.
     *
     * @return Collection<int, array<string, mixed>>
     */
    protected function pivotRows(int $budgetId): Collection
    {
        return DB::table('budget_category')->where('budget_id', $budgetId)->orderBy('id')->get()
            ->map(fn (object $row) => (array) $row)
            ->keyBy('id');
    }
}
