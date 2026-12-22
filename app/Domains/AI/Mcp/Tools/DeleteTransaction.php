<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\BalanceCheck;
use App\Domains\AI\Mcp\Tools\Contracts\ConfirmsDelete;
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
class DeleteTransaction extends WriteTool implements ConfirmsDelete
{
    public const KIND = 'transaction';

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
            'id' => $schema->integer()->description('The transaction\'s id, from find_transactions.')->required(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $message = 'Give the transaction\'s id, a whole number from find_transactions.';
        $request->validate(['id' => ['required', 'integer', 'min:1']], ['required' => $message, 'integer' => $message, 'min' => $message]);

        $id = (int) $request->get('id');
        $transaction = Transaction::query()->with(['brand.category', 'account'])->find($id)
            ?? throw ValidationException::withMessages(['id' => "No transaction has id {$id}. find_transactions gives the ids."]);

        // A leg has no delete of its own: deleting one side would leave the other paid for nothing (a card paid down by
        // money that never left), so a transfer is deleted whole
        if ($transaction->isLeg()) {
            throw ValidationException::withMessages(['id' => self::legMessage($transaction->id)]);
        }

        $what = $this->describe($transaction);
        $pending = $this->deletes->hold(self::KIND, $transaction->id, $what, $request->user()->getAuthIdentifier(), $this->clientId($request));

        return $this->answer([
            'would_delete' => $what,
            'transaction' => $this->row($transaction),
            'confirmation_id' => $pending['id'],
            'expires_at' => $pending['expires_at']->toIso8601String(),
            'next' => 'Nothing is deleted yet. Ask the person whether to delete ' . $what . '; only if they agree, call confirm_delete '
                . 'with this confirmation_id. It works once, within ' . PendingDeletes::MINUTES . ' minutes.',
        ]);
    }

    /**
     * Deletes the transaction, if it's still what the person agreed to delete. TransactionService::delete() removes
     * only the transaction's own row: an SMS it was read from keeps its transaction_id, which undo makes good again
     * by bringing the transaction back with its id.
     */
    public function confirm(int $id, string $what, ChangeRecorder $change): array
    {
        $transaction = Transaction::query()->with('brand')->find($id)
            ?? throw ValidationException::withMessages(['confirmation_id' => 'That transaction has been deleted already.']);

        // It may have become a leg since the preview (linked into a transfer): refused here too, not just at preview
        if ($transaction->isLeg()) {
            throw ValidationException::withMessages(['confirmation_id' => self::legMessage($id)]);
        }

        if (($now = $this->describe($transaction)) !== $what) {
            throw ValidationException::withMessages(['confirmation_id' => "That transaction has changed since: it's now {$now}. "
                . 'Nothing was deleted; call delete_transaction again, so the person agrees to what would go now.']);
        }

        // A balance check read from its SMS points at it, and loses it with the delete: undo ties it back
        $checks = BalanceCheck::query()->where('transaction_id', $id)->pluck('transaction_id', 'id')->map(fn ($id) => (int) $id)->all();
        $change->columnChanged(BalanceCheck::class, 'transaction_id', $checks, null);
        $change->deleted($this->transactions->delete($id));

        return [
            'deleted' => $what,
            'summary' => 'Deleted ' . $this->money($transaction->amount) . ' ' . $this->at($transaction->brand) . ' (' . $this->shortDay($transaction->created_at) . ')',
        ];
    }

    // Where a transfer's side is deleted instead
    private static function legMessage(int $id): string
    {
        return 'This is one side of a transfer between your accounts, which is deleted whole: call delete_transfer with '
            . "transaction_id {$id} (or unlink_transfer, to keep both sides as ordinary transactions).";
    }
}
