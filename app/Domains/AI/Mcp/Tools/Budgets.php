<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Concerns\DescribesBudgets;
use App\Domains\Budget\Models\Budget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('budgets')]
#[Title('Budgets')]
#[Description(
    'The current budgets, each in its current period: its id, the limit, what was spent (saved, for a saving goal), what remains, '
    . 'its status in words and the categories it counts. Give a name for one budget.'
)]
#[IsReadOnly]
class Budgets extends AskTool
{
    use DescribesBudgets;

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('A budget name, to see only that one.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $name = $request->string('name')->trim()->value();
        $budgets = $this->lookup->budgets($name);

        if ($budgets->isEmpty() && $name !== '') {
            $names = $this->lookup->budgets()->pluck('name');

            throw ValidationException::withMessages(['name' => $names->isEmpty()
                ? 'There are no current budgets.'
                : "No current budget matches \"{$name}\". The current budgets: " . $names->implode(', ') . '.']);
        }

        return $this->answer([
            'budgets' => $budgets->map(fn (Budget $budget) => self::budgetRow($budget))->all(),
        ]);
    }
}
