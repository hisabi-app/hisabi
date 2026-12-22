<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Concerns\RecordsTransfers;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use App\Domains\Transfer\Services\TransferService;
use App\Http\Resources\TransferSummary;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/**
 * What the transfer tools (add_transfer, link_transfer, unlink_transfer, settle_transfer, dismiss_transfer,
 * delete_transfer) share: a transaction or a transfer given by id, a transfer in words and as a row, and what a
 * write made recorded for undo. Writes go through TransferService, as the app's own do.
 */
abstract class TransferTool extends WriteTool
{
    use RecordsTransfers;

    // A side of a one-sided transfer, in words
    public const UNTRACKED = 'an account you don\'t track';

    public function __construct(ChangeLog $changes, protected readonly TransferService $transfers)
    {
        parent::__construct($changes);
    }

    /**
     * @return array<string, mixed>
     */
    protected function whichSchema(JsonSchema $schema, string $leg): array
    {
        return [
            'id' => $schema->integer()->description('The transfer\'s id (find_transactions gives it as transfer.id). Or give transaction_id instead.'),
            'transaction_id' => $schema->integer()->description("{$leg} (find_transactions gives ids), when no transfer id is given."),
        ];
    }

    /**
     * One transaction by its id, under $key, refused when there's none.
     */
    protected function transactionById(Request $request, string $key): Transaction
    {
        $message = "Give {$key}, a transaction's id: a whole number from find_transactions.";
        $request->validate([$key => ['required', 'integer', 'min:1']], [
            "{$key}.required" => $message,
            "{$key}.integer" => $message,
            "{$key}.min" => $message,
        ]);

        $id = (int) $request->get($key);

        return Transaction::query()->with(['brand.category', 'account'])->find($id)
            ?? throw ValidationException::withMessages([$key => "No transaction has id {$id}. find_transactions gives the ids."]);
    }

    /**
     * The transfer given by its id, or by either leg's id (transaction_id); refused when there's none. A leg still
     * waiting for its other side has none yet, which $waiting says in words for the tool.
     */
    protected function transferFrom(Request $request, string $waiting): Transfer
    {
        $request->validate([
            'id' => ['nullable', 'integer', 'min:1'],
            'transaction_id' => ['nullable', 'integer', 'min:1'],
        ], [
            'integer' => 'Ids are whole numbers, from find_transactions.',
            'min' => 'Ids are whole numbers, from find_transactions.',
        ]);

        if (filled($request->get('id'))) {
            $id = (int) $request->get('id');

            return Transfer::query()->find($id)
                ?? throw ValidationException::withMessages(['id' => "No transfer has id {$id}. find_transactions gives a leg's transfer as transfer.id."]);
        }

        if (blank($request->get('transaction_id'))) {
            throw ValidationException::withMessages(['id' => 'Give the transfer\'s id, or transaction_id: the id of either of its sides.']);
        }

        $leg = $this->transactionById($request, 'transaction_id');

        if (! $leg->isLeg()) {
            throw ValidationException::withMessages(['transaction_id' => "Transaction {$leg->id} isn't part of a transfer: it's " . $this->describe($leg) . '.']);
        }

        return $leg->linkedTransfer() ?? throw ValidationException::withMessages(['transaction_id' => $waiting]);
    }

    /**
     * The transfer with its legs and their accounts, as it is now.
     */
    protected function loaded(Transfer $transfer): Transfer
    {
        return $transfer->load(['outTransaction.account', 'inTransaction.account']);
    }

    /**
     * "2,000.00 from Everyday to Rainy day on 2026-12-03": a transfer in words, for the person to agree to. Load it
     * first (loaded()).
     */
    protected function describeTransfer(Transfer $transfer): string
    {
        return $this->moved($transfer) . ' on ' . ($transfer->outTransaction ?? $transfer->inTransaction)->created_at->format('Y-m-d');
    }

    /**
     * "2,000.00 from Everyday to Rainy day": the money a transfer moved, with what arrived when it differs, "no account
     * yet" for a side not chosen yet and "an account you don't track" for a one-sided one's missing side. Load it
     * first (loaded()).
     */
    protected function moved(Transfer $transfer): string
    {
        $out = $transfer->outTransaction;
        $in = $transfer->inTransaction;
        $received = $out && $in && abs((float) $out->amount - (float) $in->amount) >= 0.0005 ? ' (' . $this->money($in->amount) . ' received)' : '';

        return $this->money(($out ?? $in)->amount) . $received . ' from ' . $this->sideName($out) . ' to ' . $this->sideName($in);
    }

    /**
     * A transfer as the transfer tools answer with it: its accounts by name (never their numbers), amounts, day and
     * note, and both legs' ids. Load it first (loaded()).
     *
     * @return array<string, mixed>
     */
    protected function transferRow(Transfer $transfer): array
    {
        $out = $transfer->outTransaction;
        $in = $transfer->inTransaction;
        $first = $out ?? $in;

        return [
            'id' => $transfer->id,
            'label' => TransferSummary::label($in?->account),
            'from' => $out?->account?->name,
            'to' => $in?->account?->name,
            'amount' => (float) $first->amount,
            'received_amount' => (float) ($in ?? $first)->amount,
            'date' => $first->created_at->format('Y-m-d'),
            'note' => $first->note,
            'out_transaction_id' => $out?->id,
            'in_transaction_id' => $in?->id,
            // To or from an account the owner doesn't track
            'untracked' => $transfer->isOneSided(),
        ];
    }

    /**
     * "Card payment", "transfer": what a summary calls it.
     */
    protected function kindOf(Transfer $transfer): string
    {
        return strtolower(TransferSummary::label($transfer->inTransaction?->account));
    }

    // Either side of a transfer, by its account's name
    private function sideName(?Transaction $leg): string
    {
        if ($leg === null) {
            return self::UNTRACKED;
        }

        return $leg->account?->name ?? 'no account yet';
    }
}
