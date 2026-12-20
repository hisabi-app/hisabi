<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Contracts\ConfirmsDelete;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\PendingDeletes;
use App\Domains\Budget\Models\Budget;
use App\Domains\Budget\Services\BudgetService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('delete_budget')]
#[Title('Delete a budget: first step')]
#[Description(
    'The first of two steps to delete a budget, given by its id (budgets gives ids) or its name in plain words. It deletes nothing: '
    . 'it answers with what would go and a confirmation id. Ask the person; only if they agree, call confirm_delete with that id. '
    . 'Only the budget goes: its categories and their transactions stay as they are. The id works once, within '
    . PendingDeletes::MINUTES . ' minutes.'
)]
// Nothing changes until confirm_delete, which is the step an app should ask about
#[IsReadOnly]
class DeleteBudget extends BudgetTool implements ConfirmsDelete
{
    public const KIND = 'budget';

    public function __construct(ChangeLog $changes, BudgetService $budgets, private readonly PendingDeletes $deletes)
    {
        parent::__construct($changes, $budgets);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The budget\'s id, from budgets. Or give budget instead.'),
            'budget' => $schema->string()->description('The budget\'s name, like "Groceries", when no id is given.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $budget = $this->budgetFrom($request);

        $what = $this->describeBudget($budget);
        $pending = $this->deletes->hold(self::KIND, $budget->id, $what, $request->user()->getAuthIdentifier(), $this->clientId($request));

        return $this->answer([
            'would_delete' => $what,
            'budget' => self::budgetRow($budget),
            'keeps' => 'Its categories and their transactions stay as they are; only the budget goes.',
            'confirmation_id' => $pending['id'],
            'expires_at' => $pending['expires_at']->toIso8601String(),
            'next' => 'Nothing is deleted yet. Ask the person whether to delete ' . $what . '; only if they agree, call confirm_delete '
                . 'with this confirmation_id. It works once, within ' . PendingDeletes::MINUTES . ' minutes.',
        ]);
    }

    /**
     * Deletes the budget, if it's still what the person agreed to delete. Its budget_category rows are read first:
     * BudgetService::delete() detaches them (and the foreign key's cascade would take them anyway), and undo puts
     * them back with their ids once the budget is back.
     */
    public function confirm(int $id, string $what, ChangeRecorder $change): array
    {
        $budget = Budget::query()->with('categories')->find($id)
            ?? throw ValidationException::withMessages(['confirmation_id' => 'That budget has been deleted already.']);

        if (($now = $this->describeBudget($budget)) !== $what) {
            throw ValidationException::withMessages(['confirmation_id' => "That budget has changed since: it's now {$now}. "
                . 'Nothing was deleted; call delete_budget again, so the person agrees to what would go now.']);
        }

        $pivot = $this->pivotRows($id);
        $deleted = $this->budgets->delete($id);

        // Children first, as they went
        $change->rowsDeleted('budget_category', $pivot->values()->all());
        $change->deleted($deleted);

        return [
            'deleted' => $what,
            'summary' => 'Deleted ' . $this->budgetName($budget),
        ];
    }
}
