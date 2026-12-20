<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Budget\Models\Budget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('update_budget')]
#[Title('Change a budget')]
#[Description(
    'Changes a budget, given by its id (budgets gives ids) or its name in plain words: its name, amount, period, first or last day, '
    . 'or categories. What isn\'t given stays as it is. categories replaces the whole set, so give every category it should count '
    . '(budgets lists the ones it counts now). A new period needs start too, the first day it repeats from (or a custom budget\'s '
    . 'first day), YYYY-MM-DD in the owner\'s local calendar, and a custom budget needs end. The same rules as create_budget apply. '
    . 'The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class UpdateBudget extends BudgetTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The budget\'s id, from budgets. Or give budget instead.'),
            'budget' => $schema->string()->description('The budget\'s name, like "Groceries", when no id is given.'),
            'name' => $schema->string()->description('A new name.'),
            'amount' => $schema->number()->description('A new limit for each period (for a custom budget, for all of it), a positive number, two decimals at most.'),
            'period' => $schema->string()->enum(array_keys(self::PERIODS))->description('A new period: monthly, weekly, yearly or custom. Give start with it.'),
            'start' => $schema->string()->description(
                'A new first day, YYYY-MM-DD, in the owner\'s local calendar: the day a monthly (1st–28th), weekly or yearly (never 29 '
                . 'February) budget repeats from, or a custom budget\'s first day.'
            ),
            'end' => $schema->string()->description('A custom budget\'s new last day, YYYY-MM-DD, counted in full. Only for custom.'),
            'categories' => $schema->array()
                ->items($schema->string())
                ->min(1)
                ->description('Every expense category it should count, by name; this replaces the ones it counts now.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        // UpdateBudgetRequest's amount rule, and CreateBudgetRequest's for what else can change, each optional here
        $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', ...self::AMOUNT_RULES],
            'period' => ['nullable', 'string', Rule::in(array_keys(self::PERIODS))],
            'start' => ['nullable', 'string', 'date_format:Y-m-d'],
            'end' => ['nullable', 'string', 'date_format:Y-m-d'],
            'categories' => ['nullable', 'array', 'list', 'min:1'],
            'categories.*' => ['required', 'string', 'max:255'],
        ], self::messages());

        $budget = $this->budgetFrom($request);

        $name = filled($request->get('name')) ? trim($request->string('name')->value()) : null;
        $amount = filled($request->get('amount')) ? (float) $request->get('amount') : null;
        $period = filled($request->get('period')) ? $request->string('period')->value() : null;
        $start = filled($request->get('start')) ? $request->string('start')->value() : null;
        $end = filled($request->get('end')) ? $request->string('end')->value() : null;
        $categories = $request->get('categories');

        if ($name === null && $amount === null && $period === null && $start === null && $end === null && $categories === null) {
            throw ValidationException::withMessages(['budget' => 'Give at least one of name, amount, period, start, end or categories to change.']);
        }

        $this->checkDays($budget, $period, $start, $end);
        $categoryIds = $categories !== null ? $this->categoryIds($categories, (bool) $budget->saving) : null;

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($budget, $name, $amount, $period, $start, $end, $categoryIds) {
            $before = Budget::query()->findOrFail($budget->id)->getAttributes();
            $pivotBefore = $this->pivotRows($budget->id);

            $updated = $this->budgets->update(
                $budget->id,
                amount: $amount,
                name: $name,
                reoccurrence: $period !== null ? self::PERIODS[$period] : null,
                startAt: $start,
                endAt: $end,
                categoryIds: $categoryIds,
            );
            $change->updated($updated, $before);

            // The categories' rows that went and came, whole, so undo can put back exactly the ones there were
            $pivotAfter = $this->pivotRows($budget->id);
            $change->rowsDeleted('budget_category', $pivotBefore->diffKeys($pivotAfter)->values()->all());
            $change->rowsCreated('budget_category', $pivotAfter->diffKeys($pivotBefore)->values()->all());

            $after = Budget::query()->with('categories')->findOrFail($budget->id);

            return ['budget' => $after, 'summary' => $this->summary($budget, $after), 'group' => $change->group()];
        });

        return $this->answer(array_filter([
            'budget' => self::budgetRow($result['budget']),
            'changed' => $result['group'] !== null,
            'change' => $this->change($result['group'], $result['summary']),
        ], fn ($value) => $value !== null));
    }

    /**
     * A new period starts from a day given with it (the budget's own start belongs to the old period); a custom
     * budget needs a last day no earlier than its first, and only a custom budget has one.
     */
    private function checkDays(Budget $budget, ?string $period, ?string $start, ?string $end): void
    {
        $current = strtolower($budget->reoccurrence);
        $next = $period ?? $current;

        if ($period !== null && $period !== $current && $start === null) {
            throw ValidationException::withMessages(['start' => $period === 'custom'
                ? 'Give start with the new period: the custom budget\'s first day, YYYY-MM-DD, in the owner\'s local calendar.'
                : 'Give start with the new period: the first day it repeats from, YYYY-MM-DD, in the owner\'s local calendar.']);
        }

        // A period given (even unchanged) without a new start keeps the budget's own start in play, so a day it
        // already has (set before this check existed) is still caught, not just one given fresh
        $this->checkStartDay($next, $start ?? ($period !== null ? $budget->start_at->format('Y-m-d') : null));

        if ($next !== 'custom') {
            if ($end !== null) {
                throw ValidationException::withMessages(['end' => "Only a custom budget has an end; a {$next} budget starts again every period until it's deleted."]);
            }

            return;
        }

        // end_at is the first day after a custom budget
        $last = $end ?? ($current === 'custom' ? $budget->end_at?->copy()->subDay()->format('Y-m-d') : null);
        $first = $start ?? $budget->start_at->format('Y-m-d');

        if ($last === null) {
            throw ValidationException::withMessages(['end' => 'A custom budget needs its last day, end, YYYY-MM-DD.']);
        }

        if ($last < $first) {
            throw ValidationException::withMessages(['end' => "The last day, end ({$last}), can't be before the first, start ({$first})."]);
        }
    }

    /**
     * What changed, in a few words: "Changed the Groceries budget to 1,800.00 a month", "Renamed the Groceries
     * budget to Food", "Changed the Groceries budget's categories".
     */
    private function summary(Budget $before, Budget $after): string
    {
        $was = $this->budgetName($before);
        $renamed = $before->name !== $after->name;
        $moved = ! $before->start_at->isSameDay($after->start_at);
        $limit = $moved || $this->perPeriod($before) !== $this->perPeriod($after);
        $categories = $before->categories->modelKeys();
        $recategorized = collect($categories)->sort()->values()->all() !== collect($after->categories->modelKeys())->sort()->values()->all();

        $also = array_filter([
            $limit && $renamed ? "renamed it {$after->name}" : null,
            $recategorized ? 'changed its categories' : null,
        ]);
        $and = $also === [] ? '' : ', and ' . implode(' and ', $also);

        return match (true) {
            // A custom budget's days are in perPeriod(); a repeating one's start day isn't
            $limit => "Changed {$was} to " . $this->perPeriod($after)
                . ($moved && $after->reoccurrence !== Budget::CUSTOM ? ' from ' . $this->shortDay($after->start_at) : '') . $and,
            $renamed => "Renamed {$was} to {$after->name}{$and}",
            $recategorized => "Changed {$was}'s categories",
            default => "Changed {$was}",
        };
    }
}
