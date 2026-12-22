<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\BalanceCheck;
use App\Domains\AI\Mcp\Tools\Contracts\ConfirmsDelete;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\PendingDeletes;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\TransactionService;
use App\Domains\Transfer\Models\Transfer;
use App\Domains\Transfer\Services\TransferService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('delete_transfer')]
#[Title('Delete a transfer: first step')]
#[Description(
    'The first of two steps to delete a transfer between the owner\'s accounts, both its sides, by the transfer\'s id or either '
    . 'side\'s transaction id (find_transactions gives both); a side still waiting for its other side is deleted on its own. It '
    . 'deletes nothing: it answers with what would go and a confirmation id. Ask the person; only if they agree, call confirm_delete '
    . 'with that id. To keep both transactions as ordinary ones instead, use unlink_transfer. The id works once, within '
    . PendingDeletes::MINUTES . ' minutes.'
)]
// Nothing changes until confirm_delete, which is the step an app should ask about
#[IsReadOnly]
class DeleteTransfer extends TransferTool implements ConfirmsDelete
{
    public const KIND = 'transfer';

    public function __construct(
        ChangeLog $changes,
        TransferService $transfers,
        private readonly PendingDeletes $deletes,
        private readonly TransactionService $transactions,
    ) {
        parent::__construct($changes, $transfers);
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->whichSchema($schema, 'Either side\'s transaction id, or a side still waiting for its other side');
    }

    public function handle(Request $request): ResponseFactory
    {
        // A side still waiting has no transfer yet: it's deleted on its own
        $waiting = null;

        if (blank($request->get('id')) && filled($request->get('transaction_id'))) {
            $leg = $this->transactionById($request, 'transaction_id');
            $waiting = $leg->isLeg() && $leg->linkedTransfer() === null ? $leg : null;
        }

        $transfer = $waiting ? null : $this->loaded($this->transferFrom($request, ''));
        $what = $waiting ? $this->describeWaiting($waiting) : 'the ' . $this->kindOf($transfer) . ' of ' . $this->describeTransfer($transfer);
        $pending = $this->deletes->hold(
            self::KIND,
            $waiting?->id ?? $transfer->id,
            $what,
            $request->user()->getAuthIdentifier(),
            $this->clientId($request),
            $waiting ? ['waiting' => true] : [],
        );

        return $this->answer(array_filter([
            'would_delete' => $what,
            'transfer' => $transfer ? $this->transferRow($transfer) : null,
            'transaction' => $waiting ? $this->row($waiting) : null,
            'confirmation_id' => $pending['id'],
            'expires_at' => $pending['expires_at']->toIso8601String(),
            'next' => 'Nothing is deleted yet. Ask the person whether to delete ' . $what . ($waiting ? '' : ', both its sides')
                . '; only if they agree, call confirm_delete with this confirmation_id. It works once, within ' . PendingDeletes::MINUTES . ' minutes.',
        ], fn ($value) => $value !== null));
    }

    /**
     * Deletes the transfer and both its legs (or the waiting leg), if it's still what the person agreed to delete. The
     * rows are read whole first, with what goes with the legs (pairs said not to be a transfer, which cascade) and the
     * balance checks that pointed at them, so undo brings the legs and the transfer back with their ids and all of it
     * as it was. An SMS a leg was read from keeps its transaction_id, which undo makes good again.
     */
    public function confirm(int $id, string $what, ChangeRecorder $change, array $with = []): array
    {
        if ($with['waiting'] ?? false) {
            return $this->confirmWaiting($id, $what, $change);
        }

        $transfer = Transfer::query()->find($id)
            ?? throw ValidationException::withMessages(['confirmation_id' => 'That transfer has been deleted already.']);
        $transfer = $this->loaded($transfer);

        if (($now = 'the ' . $this->kindOf($transfer) . ' of ' . $this->describeTransfer($transfer)) !== $what) {
            throw ValidationException::withMessages(['confirmation_id' => "That transfer has changed since: it's now {$now}. "
                . 'Nothing was deleted; call delete_transfer again, so the person agrees to what would go now.']);
        }

        $legs = $transfer->legs();
        $ids = array_map(fn (Transaction $leg) => $leg->id, $legs);
        $this->recordWhatGoesWith($change, $ids);
        $summary = 'Deleted the ' . $this->kindOf($transfer) . ' of ' . $this->moved($transfer) . ' (' . $this->shortDay($legs[0]->created_at) . ')';

        $this->transfers->delete($id);

        // Undone in reverse: the legs first, then the transfer that points at them, then the checks
        $change->deleted($transfer);
        foreach ($legs as $leg) {
            $change->deleted($leg);
        }

        return ['deleted' => $what, 'summary' => $summary];
    }

    /**
     * @return array{deleted: string, summary: string}
     */
    private function confirmWaiting(int $id, string $what, ChangeRecorder $change): array
    {
        $leg = Transaction::query()->with('account')->find($id)
            ?? throw ValidationException::withMessages(['confirmation_id' => 'That transaction has been deleted already.']);

        if (! $leg->isLeg() || $leg->linkedTransfer() !== null || ($now = $this->describeWaiting($leg)) !== $what) {
            throw ValidationException::withMessages(['confirmation_id' => 'That transaction has changed since'
                . (isset($now) ? ": it's now {$now}" : '') . '. Nothing was deleted; call delete_transfer again, so the person agrees to what would go now.']);
        }

        $this->recordWhatGoesWith($change, [$id]);
        $change->deleted($this->transactions->delete($id));

        return [
            'deleted' => $what,
            'summary' => 'Deleted ' . $this->money($leg->amount) . ($leg->direction === Transaction::OUT ? ' out of ' : ' into ')
                . ($leg->account?->name ?? 'no account') . ' (' . $this->shortDay($leg->created_at) . ')',
        ];
    }

    /**
     * Records what deleting the legs $ids takes with it, read before it goes: the balance checks that point at them
     * (their transaction_id is emptied) and the pairs said not to be a transfer (removed with them).
     *
     * @param  array<int, int>  $ids
     */
    private function recordWhatGoesWith(ChangeRecorder $change, array $ids): void
    {
        $checks = BalanceCheck::query()->whereIn('transaction_id', $ids)->pluck('transaction_id', 'id')->map(fn ($id) => (int) $id)->all();
        $change->columnChanged(BalanceCheck::class, 'transaction_id', $checks, null);

        $dismissals = DB::table('transfer_dismissals')
            ->whereIn('out_transaction_id', $ids)
            ->orWhereIn('in_transaction_id', $ids)
            ->orderBy('id')
            ->get()
            ->all();
        $change->rowsDeleted('transfer_dismissals', $dismissals);
    }

    // "2,000.00 out of Everyday on 2026-12-03, waiting for its other side"
    private function describeWaiting(Transaction $leg): string
    {
        return $this->money($leg->amount) . ($leg->direction === Transaction::OUT ? ' out of ' : ' into ') . ($leg->account?->name ?? 'no account')
            . ' on ' . $leg->created_at->format('Y-m-d') . ', waiting for its other side';
    }
}
