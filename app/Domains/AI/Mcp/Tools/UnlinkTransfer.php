<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Concerns\RecordsBalanceChecks;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\TransferDismissal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('unlink_transfer')]
#[Title('Unlink a transfer')]
#[Description(
    'Undoes a link: the two sides of a transfer become ordinary transactions again, each with the brand it had before it was linked '
    . '(one without a brand shows in Needs you, to pick one), and the pair isn\'t suggested as a transfer again. Both transactions '
    . 'stay. Give the transfer\'s id, or either side\'s transaction id. To remove the money from Hisabi altogether, use '
    . 'delete_transfer instead. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class UnlinkTransfer extends TransferTool
{
    use RecordsBalanceChecks;

    public function schema(JsonSchema $schema): array
    {
        return $this->whichSchema($schema, 'Either side\'s transaction id');
    }

    public function handle(Request $request): ResponseFactory
    {
        $transfer = $this->transferFrom($request, 'This side is waiting for its other side: nothing is linked yet. settle_transfer says where it went.');

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($transfer) {
            // Read whole first: the transfer row goes, and each leg changes back
            $transfer = $this->loaded($transfer->fresh());
            $legs = collect($transfer->legs());
            $before = $legs->mapWithKeys(fn (Transaction $leg) => [$leg->id => $leg->getAttributes()]);
            $what = $this->moved($transfer);
            $pair = [$transfer->out_transaction_id, $transfer->in_transaction_id];
            $dismissed = $pair[0] !== null && $pair[1] !== null
                && TransferDismissal::query()->where('out_transaction_id', $pair[0])->where('in_transaction_id', $pair[1])->exists();

            // A moved row going back to its old account (TransferService::restoreMoved()) can lose the balance
            // check its SMS carried there; updated($transaction, $before) already carries its account
            $transactionIds = $legs->pluck('id')->all();
            $checksBefore = $this->smsChecksOf($transactionIds);

            $unlinked = $this->transfers->unlink($transfer->id);

            $change->deleted($transfer);
            $unlinked->each(fn (Transaction $transaction) => $change->updated($transaction, $before[$transaction->id]));

            $checksAfter = $this->smsChecksOf($transactionIds);
            $removed = $checksBefore->except($checksAfter->keys()->all())->map(fn ($check) => $check->getAttributes())->values()->all();
            if ($removed !== []) {
                $change->rowsDeleted('balance_checks', $removed);
            }

            // The pair is remembered as not a transfer, unless it was already
            if ($pair[0] !== null && $pair[1] !== null && ! $dismissed) {
                $change->created(TransferDismissal::query()->where('out_transaction_id', $pair[0])->where('in_transaction_id', $pair[1])->firstOrFail());
            }

            return [
                'transactions' => $unlinked,
                'summary' => "Unlinked the {$this->kindOf($transfer)} of {$what}",
                'group' => $change->group(),
            ];
        });

        /** @var Collection<int, Transaction> $transactions */
        $transactions = Transaction::query()->with(['brand.category', 'account'])->whereKey($result['transactions']->pluck('id'))->orderBy('id')->get();

        return $this->answer(array_filter([
            'transactions' => $transactions->map(fn (Transaction $transaction) => $this->row($transaction))->all(),
            'without_brand' => $transactions->contains(fn (Transaction $transaction) => $transaction->brand_id === null)
                ? 'A side that had no brand before it was linked has none now: it shows in Needs you, and counts in no total until it has one (update_transaction gives it one).'
                : null,
            'change' => $this->change($result['group'], $result['summary']),
        ], fn ($value) => $value !== null));
    }
}
