<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('link_transfer')]
#[Title('Link two transactions as a transfer')]
#[Description(
    'Links two transactions already in Hisabi as one transfer between the owner\'s accounts: the money that left one account and the '
    . 'same money arriving on another, by their ids (find_transactions; overview lists pairs that look like a transfer). Both must be '
    . 'on accounts, two different ones, and neither already part of a transfer. They stop counting as spending or income; a brand '
    . 'either had is kept on the transfer, so unlink_transfer gives it back. When a pair is not a transfer, use dismiss_transfer '
    . 'instead. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class LinkTransfer extends TransferTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'out_transaction_id' => $schema->integer()->description('The id of the money that left an account.')->required(),
            'in_transaction_id' => $schema->integer()->description('The id of the same money arriving on another account.')->required(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $out = $this->transactionById($request, 'out_transaction_id');
        $in = $this->transactionById($request, 'in_transaction_id');

        if ($out->id === $in->id) {
            throw ValidationException::withMessages(['in_transaction_id' => 'Give two different transactions: the money out and the money in.']);
        }

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($out, $in) {
            $before = [$out->id => Transaction::query()->findOrFail($out->id)->getAttributes(), $in->id => Transaction::query()->findOrFail($in->id)->getAttributes()];

            // TransferService refuses what isn't a transfer (the same account, the wrong ways, a leg already linked)
            $transfer = $this->loaded($this->transfers->link($out->id, $in->id));

            $change->updated($transfer->outTransaction, $before[$out->id]);
            $change->updated($transfer->inTransaction, $before[$in->id]);
            $change->created($transfer);

            return [
                'transfer' => $transfer,
                'summary' => 'Linked ' . $this->moved($transfer) . ' as a ' . $this->kindOf($transfer),
                'group' => $change->group(),
            ];
        });

        /** @var Transfer $transfer */
        $transfer = $result['transfer'];

        return $this->answer([
            'transfer' => $this->transferRow($transfer),
            'change' => $this->change($result['group'], $result['summary']),
        ]);
    }
}
