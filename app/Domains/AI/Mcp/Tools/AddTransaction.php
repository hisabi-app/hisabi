<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\TransactionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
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
    . 'the day it happened in the owner\'s local calendar (YYYY-MM-DD, required: Hisabi has no other way to know which day was meant), '
    . 'optionally the time it happened today, and an optional category and note. Whether it is spending or income comes from the '
    . 'brand\'s category; money the "wrong" way for it (a refund at a spending brand, or its mirror) is stored negative in that '
    . 'category instead, so its total nets it rather than double counting it. The brand is matched like '
    . 'an SMS merchant (a brand whose name or alias appears in what you write); give category too when a name like "Others" exists in '
    . 'more than one category, so Hisabi knows which one. When none matches, a new brand with that name is made, without a category, '
    . 'unless the name is too short, wildcard-shaped, or close enough to an existing brand that it would go on to catch unrelated SMS '
    . 'merchants later, which is refused instead. Give the account it moved on (its name or id, from list_accounts) when known; a '
    . 'closed account is refused. The change is logged and can be undone with undo_change.'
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
            'date' => $schema->string()
                ->description('The day it happened, YYYY-MM-DD, in the owner\'s local calendar. Not in the future. Required: Hisabi records a day, never a moment, and has no other way to know which one was meant.')
                ->required(),
            'time' => $schema->string()->description('The owner\'s local time it happened, HH:MM, when it was today: a balance checked earlier the same day still counts after it. Leave out for a day that isn\'t today.'),
            'category' => $schema->string()->description('A category name, to pick the right brand when its name (like "Others") exists in more than one category.'),
            'note' => $schema->string()->description('A note, if any.'),
            'account' => $schema->string()->description('The account the money moved on: its name or id, from list_accounts. Open accounts only.'),
            'direction' => $schema->string()->enum([Transaction::OUT, Transaction::IN])
                ->description('Which way the money moved on the account. Best left out: Hisabi takes in for an income brand and out for the rest. Spending or income still comes from the brand\'s category.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:' . self::MAX_AMOUNT],
            'brand' => ['required', 'string', 'max:255'],
            'date' => ['required', 'string', 'date_format:Y-m-d'],
            'time' => ['nullable', 'string', 'date_format:H:i'],
            'category' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:1000'],
            'direction' => ['nullable', Rule::in([Transaction::OUT, Transaction::IN])],
        ], [
            'amount.required' => 'Give the amount, a positive number like 45.5.',
            'amount.numeric' => 'The amount is a positive number, like 45.5.',
            'amount.gt' => 'The amount is a positive number, like 45.5: spending or income comes from the brand\'s category.',
            'amount.max' => 'The amount is too large.',
            'brand.required' => 'Give the brand (merchant) in plain words, like "Corner Shop".',
            'brand.max' => 'The brand name is too long; 255 characters at most.',
            'date.required' => 'Give the day it happened, YYYY-MM-DD, in the owner\'s local calendar.',
            'date.date_format' => 'Dates must be YYYY-MM-DD, like 2026-01-31.',
            'time.date_format' => 'The time is HH:MM, like 18:30.',
            'category.max' => 'The category name is too long; 255 characters at most.',
            'note.max' => 'The note is too long; 1000 characters at most.',
            'direction.in' => 'The direction is out or in.',
        ]);

        $amount = (float) $request->get('amount');
        $name = trim($request->string('brand')->value());
        // Validated above as required and YYYY-MM-DD; day() also refuses one in the future
        $date = $this->day($request);
        // Given, a day stores at that moment instead of 00:00, so a balance checked earlier the same day still counts it (B6)
        $time = filled($request->get('time')) ? $request->string('time')->value() . ':00' : null;
        $createdAt = $time !== null ? "{$date} {$time}" : $date;
        $category = $this->category($request);
        $note = $request->string('note')->trim()->value() ?: null;
        $account = filled($request->get('account')) ? $this->accountNamed($request->get('account')) : null;
        $direction = $request->string('direction')->value() ?: null;

        if ($account) {
            $this->refuseClosed($account);
        }

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($amount, $name, $createdAt, $category, $note, $account, $direction) {
            [$brand, $isNew] = $this->brandNamed($name, $category);

            if ($isNew) {
                $change->created($brand);
            }

            $brand->loadMissing('category');
            $transaction = $this->transactions->create(
                amount: $amount,
                brandId: $brand->id,
                createdAt: $createdAt,
                note: $note,
                accountId: $account?->id,
                direction: $direction ?? Transaction::directionFor($brand->category?->type),
            );
            $change->created($transaction);
            $transaction->setRelation('brand', $brand)->setRelation('account', $account);

            return [
                'transaction' => $transaction,
                'new_brand' => $isNew,
                // Always shown positive (B5): a refund is stored negative, the sign isn't the point of a summary
                'summary' => 'Added ' . $this->money(abs($transaction->amount)) . ' ' . $this->at($brand) . ($account ? " on {$account->name}" : ''),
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
