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

#[Name('create_budget')]
#[Title('Create a budget')]
#[Description(
    'Creates a budget the way Hisabi\'s own budget form does: a name, a positive amount, the period (monthly, weekly or yearly, which '
    . 'start again every period, or custom, which runs once from start to end), the first day, and the expense categories whose '
    . 'spending it counts, by name (list_categories gives them). start is required: the form takes it from the owner\'s own calendar '
    . '(the first day of the current month, week from Monday, or year, for a budget that repeats), and the server can\'t tell which day '
    . 'it is where the owner is. Budgets made here count spending, as the form\'s do; Hisabi makes no saving goals. The change is logged '
    . 'and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class CreateBudget extends BudgetTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('The budget\'s name, like "Groceries".')->required(),
            'amount' => $schema->number()
                ->description('The limit for each period (for a custom budget, for all of it), a positive number in the owner\'s currency, two decimals at most.')
                ->required(),
            'period' => $schema->string()->enum(array_keys(self::PERIODS))
                ->description('monthly, weekly or yearly (it starts again every period), or custom (once, from start to end).')
                ->required(),
            'start' => $schema->string()
                ->description(
                    'The first day, YYYY-MM-DD, in the owner\'s local calendar. For a monthly, weekly or yearly budget, the first day of its '
                    . 'first period, which every later one repeats from: Hisabi\'s form uses the 1st of this month, this week\'s Monday, or '
                    . '1 January; a monthly budget repeats from the 1st–28th, and a yearly one never from 29 February. Required: the server '
                    . 'can\'t tell which day it is where the owner is.'
                )
                ->required(),
            'end' => $schema->string()->description('A custom budget\'s last day, YYYY-MM-DD, counted in full. Only for custom.'),
            'categories' => $schema->array()
                ->items($schema->string())
                ->min(1)
                ->description('The expense categories whose spending it counts, by name, like ["Groceries", "Dining"].')
                ->required(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        // CreateBudgetRequest's rules, with names for the categories and the form's own periods
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'amount' => ['required', ...self::AMOUNT_RULES],
            'period' => ['required', 'string', Rule::in(array_keys(self::PERIODS))],
            'start' => ['required', 'string', 'date_format:Y-m-d'],
            // The last day of a custom budget; recurring budgets don't end
            'end' => ['exclude_unless:period,custom', 'required', 'string', 'date_format:Y-m-d', 'after_or_equal:start'],
            'categories' => ['required', 'array', 'list', 'min:1'],
            'categories.*' => ['required', 'string', 'max:255'],
        ], self::messages());

        $period = $request->string('period')->value();

        if ($period !== 'custom' && filled($request->get('end'))) {
            throw ValidationException::withMessages(['end' => "Only a custom budget has an end; a {$period} budget starts again every period until it's deleted."]);
        }

        $name = trim($request->string('name')->value());
        $amount = (float) $request->get('amount');
        $start = $request->string('start')->value();
        $end = $period === 'custom' ? $request->string('end')->value() : null;

        // A monthly or yearly budget from a day the app's form never sends (29th-31st, or 29 Feb) drifts to the wrong dates
        $this->checkStartDay($period, $start);

        $categoryIds = $this->categoryIds($request->get('categories'));

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($name, $amount, $period, $start, $end, $categoryIds) {
            $created = $this->budgets->create(
                name: $name,
                amount: $amount,
                reoccurrence: self::PERIODS[$period],
                startAt: $start,
                endAt: $end,
                categoryIds: $categoryIds,
            );
            $change->created($created);
            $change->rowsCreated('budget_category', $this->pivotRows($created->id)->values()->all());

            $budget = Budget::query()->with('categories')->findOrFail($created->id);

            return [
                'budget' => $budget,
                'summary' => 'Created ' . $this->budgetName($budget) . ', ' . $this->perPeriod($budget),
                'group' => $change->group(),
            ];
        });

        return $this->answer([
            'budget' => self::budgetRow($result['budget']),
            'change' => $this->change($result['group'], $result['summary']),
        ]);
    }
}
