<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Transaction\Services\TransactionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('add_transaction')]
#[Title('Add a transaction')]
#[Description(
    'Records money that moved, the way adding one by hand in Hisabi does: a positive amount, the brand (merchant) in plain words, '
    . 'the day and an optional note. Whether it is spending or income comes from the brand\'s category. The brand is matched '
    . 'like an SMS merchant (a brand whose name or alias appears in what you write); when none matches, a new brand with that name '
    . 'is made, without a category. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class AddTransaction extends WriteTool
{
    // transactions.amount is decimal(15,3)
    public const MAX_AMOUNT = 999999999999;

    public function __construct(ChangeLog $changes, private readonly TransactionService $transactions)
    {
        parent::__construct($changes);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'amount' => $schema->number()->description('How much, a positive number in the owner\'s currency, like 45.5.')->required(),
            'brand' => $schema->string()->description('The brand (merchant) in plain words, like "Corner Shop".')->required(),
            'date' => $schema->string()->description('The day it happened, YYYY-MM-DD, today by default. Not in the future.'),
            'note' => $schema->string()->description('A note, if any.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:' . self::MAX_AMOUNT],
            'brand' => ['required', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:1000'],
        ], [
            'amount.required' => 'Give the amount, a positive number like 45.5.',
            'amount.numeric' => 'The amount is a positive number, like 45.5.',
            'amount.gt' => 'The amount is a positive number, like 45.5: spending or income comes from the brand\'s category.',
            'amount.max' => 'The amount is too large.',
            'brand.required' => 'Give the brand (merchant) in plain words, like "Corner Shop".',
            'brand.max' => 'The brand name is too long; 255 characters at most.',
            'note.max' => 'The note is too long; 1000 characters at most.',
        ]);

        $amount = (float) $request->get('amount');
        $name = trim($request->string('brand')->value());
        $date = $this->day($request) ?? now()->format('Y-m-d');
        $note = $request->string('note')->trim()->value() ?: null;

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($amount, $name, $date, $note) {
            [$brand, $isNew] = $this->brandNamed($name);

            if ($isNew) {
                $change->created($brand);
            }

            $transaction = $this->transactions->create(amount: $amount, brandId: $brand->id, createdAt: $date, note: $note);
            $change->created($transaction);
            $transaction->setRelation('brand', $brand->loadMissing('category'));

            return [
                'transaction' => $transaction,
                'new_brand' => $isNew,
                'summary' => 'Added ' . $this->money($transaction->amount) . ' ' . $this->at($brand),
                'group' => $change->group(),
            ];
        });

        return $this->answer(array_filter([
            'transaction' => $this->row($result['transaction']),
            'new_brand' => $result['new_brand'],
            'new_brand_note' => $result['new_brand'] ? $this->newBrandNote($result['transaction']->brand) : null,
            'change' => $this->change($result['group'], $result['summary']),
        ], fn ($value) => $value !== null));
    }
}
