<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\PendingDeletes;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('delete_transaction')]
#[Title('Delete a transaction: first step')]
#[Description(
    'The first of two steps to delete a transaction, by its id (find_transactions gives ids). It deletes nothing: it answers with '
    . 'what would go and a confirmation id. Ask the person; only if they agree, call confirm_delete with that id. '
    . 'The id works once, within ' . PendingDeletes::MINUTES . ' minutes.'
)]
// Nothing changes until confirm_delete, which is the step an app should ask about
#[IsReadOnly]
class DeleteTransaction extends WriteTool
{
    public function __construct(ChangeLog $changes, private readonly PendingDeletes $deletes)
    {
        parent::__construct($changes);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The transaction\'s id, from find_transactions.')->required(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $message = 'Give the transaction\'s id, a whole number from find_transactions.';
        $request->validate(['id' => ['required', 'integer', 'min:1']], ['required' => $message, 'integer' => $message, 'min' => $message]);

        $id = (int) $request->get('id');
        $transaction = Transaction::query()->with('brand.category')->find($id)
            ?? throw ValidationException::withMessages(['id' => "No transaction has id {$id}. find_transactions gives the ids."]);

        $what = $this->describe($transaction);
        $pending = $this->deletes->hold('transaction', $transaction->id, $what, $request->user()->getAuthIdentifier(), $this->clientId($request));

        return $this->answer([
            'would_delete' => $what,
            'transaction' => $this->row($transaction),
            'confirmation_id' => $pending['id'],
            'expires_at' => $pending['expires_at']->toIso8601String(),
            'next' => 'Nothing is deleted yet. Ask the person whether to delete ' . $what . '; only if they agree, call confirm_delete '
                . 'with this confirmation_id. It works once, within ' . PendingDeletes::MINUTES . ' minutes.',
        ]);
    }
}
