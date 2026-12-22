<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Transfer\Models\TransferDismissal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('dismiss_transfer')]
#[Title('Say two transactions are not a transfer')]
#[Description(
    'Says a pair that looks like a transfer (overview lists them under transfers) isn\'t one: the money out on one account and the '
    . 'money in on another, by their ids. Both stay as they are, and Hisabi doesn\'t suggest the pair again. To link them as a '
    . 'transfer instead, use link_transfer. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class DismissTransfer extends TransferTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'out_transaction_id' => $schema->integer()->description('The id of the money that left an account.')->required(),
            'in_transaction_id' => $schema->integer()->description('The id of the money that arrived on another account.')->required(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $out = $this->transactionById($request, 'out_transaction_id');
        $in = $this->transactionById($request, 'in_transaction_id');

        if ($out->id === $in->id) {
            throw ValidationException::withMessages(['in_transaction_id' => 'Give two different transactions: the money out and the money in.']);
        }

        // Taken the way Needs you pairs them, whichever way round they were given
        if ($out->movesIn() && ! $in->movesIn()) {
            [$out, $in] = [$in, $out];
        }

        if ($out->movesIn() === $in->movesIn()) {
            throw ValidationException::withMessages(['in_transaction_id' => 'Both moved money ' . ($out->movesIn() ? 'in' : 'out') . '; a transfer pairs money out with money in.']);
        }

        $linked = $out->linkedTransfer();

        if ($linked !== null && (int) $linked->in_transaction_id === $in->id) {
            throw ValidationException::withMessages(['in_transaction_id' => 'These two are linked as a transfer. unlink_transfer undoes the link, and remembers they aren\'t one.']);
        }

        $what = $this->money(abs($out->amount)) . ' out of ' . ($out->account?->name ?? 'no account') . ' and ' . $this->money(abs($in->amount)) . ' into ' . ($in->account?->name ?? 'no account');

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($out, $in, $what) {
            $existing = TransferDismissal::query()->where('out_transaction_id', $out->id)->where('in_transaction_id', $in->id)->exists();

            $this->transfers->dismiss($out->id, $in->id);

            if (! $existing) {
                $change->created(TransferDismissal::query()->where('out_transaction_id', $out->id)->where('in_transaction_id', $in->id)->firstOrFail());
            }

            return [
                'summary' => "Said {$what} aren't a transfer",
                'group' => $change->group(),
            ];
        });

        return $this->answer(array_filter([
            'dismissed' => "{$what}: Hisabi won't suggest them as a transfer again.",
            'already' => $result['group'] === null ? 'They were already marked as not a transfer; nothing changed.' : null,
            'change' => $this->change($result['group'], $result['summary']),
        ], fn ($value) => $value !== null));
    }
}
