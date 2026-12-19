<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\PendingDeletes;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\TransactionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use LogicException;

#[Name('confirm_delete')]
#[Title('Confirm a delete')]
#[Description(
    'Deletes what a delete_* tool described, by the confirmation id it gave. Call it only once the person has agreed to that delete. '
    . 'An id works once, within ' . PendingDeletes::MINUTES . ' minutes, and only for the app that asked for it. '
    . 'The delete is logged and can be undone with undo_change.'
)]
#[IsDestructive]
class ConfirmDelete extends WriteTool
{
    public function __construct(
        ChangeLog $changes,
        private readonly PendingDeletes $deletes,
        private readonly TransactionService $transactions,
    ) {
        parent::__construct($changes);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'confirmation_id' => $schema->string()->description('The confirmation id a delete_* tool answered with.')->required(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate(['confirmation_id' => ['required', 'string']], [
            'required' => 'Give the confirmation id a delete_* tool answered with.',
            'string' => 'Give the confirmation id a delete_* tool answered with.',
        ]);

        $pending = $this->deletes->take($request->string('confirmation_id')->trim()->value(), $request->user()->getAuthIdentifier(), $this->clientId($request))
            ?? throw ValidationException::withMessages(['confirmation_id' => 'That confirmation id is unknown, has expired (ids last '
                . PendingDeletes::MINUTES . ' minutes), or was used already. Nothing was deleted; call the delete_* tool again for a new one.']);

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), fn (ChangeRecorder $change) => match ($pending['kind']) {
            'transaction' => $this->deleteTransaction($pending['id'], $pending['what'], $change),
            default => throw new LogicException("Unknown kind of delete: {$pending['kind']}"),
        });

        return $this->answer([
            'deleted' => $result['deleted'],
            'change' => $this->change($result['group'], $result['summary']),
        ]);
    }

    /**
     * Deletes the transaction, if it's still what the person agreed to delete. TransactionService::delete() removes
     * only the transaction's own row: an SMS it was read from keeps its transaction_id, which undo makes good again
     * by bringing the transaction back with its id.
     *
     * @return array{deleted: string, summary: string, group: ?string}
     */
    private function deleteTransaction(int $id, string $what, ChangeRecorder $change): array
    {
        $transaction = Transaction::query()->with('brand')->find($id)
            ?? throw ValidationException::withMessages(['confirmation_id' => 'That transaction has been deleted already.']);

        if (($now = $this->describe($transaction)) !== $what) {
            throw ValidationException::withMessages(['confirmation_id' => "That transaction has changed since: it's now {$now}. "
                . 'Nothing was deleted; call delete_transaction again, so the person agrees to what would go now.']);
        }

        $change->deleted($this->transactions->delete($id));

        return [
            'deleted' => $what,
            'summary' => 'Deleted ' . $this->money($transaction->amount) . ' ' . $this->at($transaction->brand) . ' (' . $this->shortDay($transaction->created_at) . ')',
            'group' => $change->group(),
        ];
    }
}
