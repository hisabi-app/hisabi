<?php

namespace App\Domains\AI\Mcp\Tools\Concerns;

use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;

/**
 * Recording what TransferService::settle() linked or made for a leg, so undo takes exactly that away again.
 */
trait RecordsTransfers
{
    /**
     * Records the transfer $leg is on now as made by this change, and its other leg too when that leg is newer than
     * $lastTransactionId (made by this change; an older one was already there, waiting, and stays when undone,
     * waiting again). Null when $leg is on no transfer.
     */
    protected function recordNewTransfer(ChangeRecorder $change, Transaction $leg, int $lastTransactionId): ?Transfer
    {
        $transfer = Transfer::query()
            ->where('out_transaction_id', $leg->id)
            ->orWhere('in_transaction_id', $leg->id)
            ->first();

        if ($transfer === null) {
            return null;
        }

        $change->created($transfer);
        $otherId = (int) $transfer->out_transaction_id === $leg->id ? $transfer->in_transaction_id : $transfer->out_transaction_id;

        if ($otherId !== null && (int) $otherId > $lastTransactionId) {
            $change->created(Transaction::query()->findOrFail($otherId));
        }

        return $transfer;
    }
}
