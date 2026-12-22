<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('settle_transfer')]
#[Title('Say where a transfer went')]
#[Description(
    'Answers "Where did it go?" for one side of a transfer still waiting for its other side (overview lists them as waiting_legs; '
    . 'find_transactions with kind transfer shows each one\'s transfer.waiting), by its transaction id, with exactly one of: account, '
    . 'the owner\'s other account it went to or came from (the side waiting there with the same amount within 4 days is linked, or '
    . 'made when there\'s none); untracked: true, for an account the owner doesn\'t track (it stays one-sided); or brand, when it '
    . 'wasn\'t a transfer at all (it becomes an ordinary transaction at that brand, matched like add_transaction\'s, with category to '
    . 'pick between brands of one name; money in at a spending brand is a refund). The change is logged and can be undone with '
    . 'undo_change.'
)]
#[IsDestructive(false)]
class SettleTransfer extends TransferTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'transaction_id' => $schema->integer()->description('The waiting side\'s transaction id.')->required(),
            'account' => $schema->string()->description('The other account: its name or id, from list_accounts. Open accounts only.'),
            'untracked' => $schema->boolean()->description('True when the other side is an account the owner doesn\'t track.'),
            'brand' => $schema->string()->description('The brand (merchant) in plain words, when it wasn\'t a transfer.'),
            'category' => $schema->string()->description('A category name, with brand, when its name (like "Others") exists in more than one category.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate([
            'untracked' => ['nullable', 'boolean'],
            'brand' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
        ], [
            'untracked.boolean' => 'untracked is true or false.',
            'brand.max' => 'The brand name is too long; 255 characters at most.',
            'category.max' => 'The category name is too long; 255 characters at most.',
        ]);

        $leg = $this->transactionById($request, 'transaction_id');
        $untracked = (bool) $request->boolean('untracked');
        $name = filled($request->get('brand')) ? trim($request->string('brand')->value()) : null;
        $account = filled($request->get('account')) ? $this->accountNamed($request->get('account')) : null;

        if (count(array_filter([$account !== null, $untracked, $name !== null])) !== 1) {
            throw ValidationException::withMessages(['account' => 'Give exactly one of: account (the other side\'s account), untracked: true, or brand (it wasn\'t a transfer).']);
        }

        if (! $leg->isLeg()) {
            throw ValidationException::withMessages(['transaction_id' => "Transaction {$leg->id} isn't part of a transfer: it's " . $this->describe($leg) . '.']);
        }

        if ($leg->linkedTransfer() !== null) {
            throw ValidationException::withMessages(['transaction_id' => 'This side isn\'t waiting: it\'s part of a transfer already. unlink_transfer undoes the link.']);
        }

        if ($account) {
            $this->refuseClosed($account);
        }

        $category = $name !== null ? $this->category($request) : null;

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($leg, $account, $untracked, $name, $category) {
            $before = Transaction::query()->findOrFail($leg->id)->getAttributes();
            $lastTransactionId = (int) Transaction::query()->max('id');
            $was = $this->money($leg->amount) . ($leg->direction === Transaction::OUT ? ' out of ' : ' into ') . ($leg->account?->name ?? 'no account');

            if ($name !== null) {
                [$brand, $isNew] = $this->brandNamed($name, $category);

                if ($isNew) {
                    $change->created($brand);
                }

                $settled = $this->transfers->settle($leg->id, brandId: $brand->id)->first();
                $change->updated($settled, $before);

                return [
                    'leg' => $settled,
                    'new_brand' => $isNew ? $brand : null,
                    'summary' => "Said {$was} was at {$brand->name}, not a transfer",
                    'group' => $change->group(),
                ];
            }

            $this->transfers->settle($leg->id, accountId: $account?->id, untracked: $untracked);
            $this->recordNewTransfer($change, $leg, $lastTransactionId);
            $where = $account?->name ?? TransferTool::UNTRACKED;

            return [
                'leg' => $leg->fresh(),
                'new_brand' => null,
                'summary' => "Said {$was} " . ($leg->direction === Transaction::OUT ? "went to {$where}" : "came from {$where}"),
                'group' => $change->group(),
            ];
        });

        $settled = Transaction::query()->with(['brand.category', 'account'])->findOrFail($result['leg']->id);

        return $this->answer(array_filter([
            'transaction' => $this->row($settled),
            'new_brand_note' => $result['new_brand'] ? $this->newBrandNote($result['new_brand']) : null,
            'change' => $this->change($result['group'], $result['summary']),
        ], fn ($value) => $value !== null));
    }
}
