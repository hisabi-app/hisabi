<?php

namespace App\Domains\AI\Mcp\Tools;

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
    'The current budgets, each in its current period: the limit, what was spent (saved, for a saving goal), what remains '
    . 'and its status in words. Give a name for one budget.'
)]
#[IsReadOnly]
class Budgets extends AskTool
{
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
            'budgets' => $budgets->map(fn (Budget $budget) => self::row($budget))->all(),
        ]);
    }

    /**
     * A budget as the app shows it: status in words ("Over by 310", "Ahead of pace"), never a code.
     *
     * @return array<string, mixed>
     */
    private static function row(Budget $budget): array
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
            'name' => $budget->name,
            'limit' => (float) $budget->amount,
            $budget->is_saving ? 'saved' : 'spent' => $spent,
            'remaining' => $remaining,
            'status' => $status,
            'from' => $start->format('Y-m-d'),
            // The window ends where the next one starts
            'to' => $end->copy()->subDay()->format('Y-m-d'),
        ];
    }
}
