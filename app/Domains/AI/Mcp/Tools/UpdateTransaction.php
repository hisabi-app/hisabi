<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Brand\Models\Brand;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\TransactionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('update_transaction')]
#[Title('Change a transaction')]
#[Description(
    'Changes a transaction\'s amount, brand, day, category or note, by its id (find_transactions gives ids); what isn\'t given stays '
    . 'as it is, and an empty note clears it. The brand is matched like an SMS merchant, or made new without a category, as in '
    . 'add_transaction: a new name too short, wildcard-shaped, or close enough to an existing brand to later catch unrelated SMS '
    . 'merchants is refused instead. Give category with brand when its name (like "Others") exists in more than one category, so '
    . 'Hisabi knows which one; category alone, with no brand, is refused. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class UpdateTransaction extends WriteTool
{
    public function __construct(ChangeLog $changes, private readonly TransactionService $transactions)
    {
        parent::__construct($changes);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The transaction\'s id, from find_transactions.')->required(),
            'amount' => $schema->number()->description('The new amount, a positive number.'),
            'brand' => $schema->string()->description('The new brand (merchant) in plain words.'),
            'date' => $schema->string()->description('The new day, YYYY-MM-DD. Not in the future.'),
            'category' => $schema->string()->description('A category name, to pick the right brand when its name (like "Others") exists in more than one category. Needs brand too.'),
            'note' => $schema->string()->description('The new note; an empty one clears it.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'amount' => ['nullable', 'numeric', 'gt:0', 'max:' . AddTransaction::MAX_AMOUNT],
            'brand' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:1000'],
        ], [
            'id.required' => 'Give the transaction\'s id, from find_transactions.',
            'id.integer' => 'The id is a whole number, from find_transactions.',
            'id.min' => 'The id is a whole number, from find_transactions.',
            'amount.numeric' => 'The amount is a positive number, like 45.5.',
            'amount.gt' => 'The amount is a positive number, like 45.5: spending or income comes from the brand\'s category.',
            'amount.max' => 'The amount is too large.',
            'brand.max' => 'The brand name is too long; 255 characters at most.',
            'category.max' => 'The category name is too long; 255 characters at most.',
            'note.max' => 'The note is too long; 1000 characters at most.',
        ]);

        $id = (int) $request->get('id');
        $amount = filled($request->get('amount')) ? (float) $request->get('amount') : null;
        $name = filled($request->get('brand')) ? trim($request->string('brand')->value()) : null;
        $date = $this->day($request);
        // Not given (or null) leaves the note; an empty one clears it, as in the app
        $note = $request->get('note') !== null ? $request->string('note')->trim()->value() : null;
        $category = $this->category($request);

        if ($category && $name === null) {
            throw ValidationException::withMessages(['brand' => 'Give the brand with the category.']);
        }

        if ($amount === null && $name === null && $date === null && $note === null) {
            throw ValidationException::withMessages(['id' => 'Give at least one of amount, brand, date or note to change.']);
        }

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($id, $amount, $name, $date, $category, $note) {
            $transaction = Transaction::query()->with('brand')->find($id)
                ?? throw ValidationException::withMessages(['id' => "No transaction has id {$id}. find_transactions gives the ids."]);
            $before = $transaction->getAttributes();

            [$brand, $isNew] = $name !== null ? $this->brandNamed($name, $category) : [null, false];

            if ($isNew) {
                $change->created($brand);
            }

            $updated = $this->transactions->update(
                $id,
                amount: $amount,
                brandId: $brand?->id,
                // The same day again keeps the time it has (an SMS's), which the date alone would set to midnight
                createdAt: $date !== null && $date !== $transaction->created_at->format('Y-m-d') ? $date : null,
                note: $note,
            );
            $change->updated($updated, $before);
            $updated->setRelation('brand', ($brand ?? $transaction->brand)?->loadMissing('category'));

            return [
                'transaction' => $updated,
                'new_brand' => $isNew,
                'summary' => $this->summary($transaction, $updated),
                'group' => $change->group(),
            ];
        });

        return $this->answer(array_filter([
            'transaction' => $this->row($result['transaction']),
            'changed' => $result['group'] !== null,
            'new_brand' => $result['new_brand'],
            'new_brand_note' => $result['new_brand'] ? $this->newBrandNote($result['transaction']->brand) : null,
            'change' => $this->change($result['group'], $result['summary']),
        ], fn ($value) => $value !== null));
    }

    /**
     * What changed, in a few words: "Changed 120.00 at Corner Shop to 125.00", "Moved 45.00 from Corner Shop
     * to Green Bakery", "Changed the note on 45.00 at Corner Shop".
     */
    private function summary(Transaction $before, Transaction $after): string
    {
        $amount = abs($before->amount - $after->amount) >= 0.0005;
        $brand = (int) $before->brand_id !== (int) $after->brand_id;
        $day = ! $before->created_at->isSameDay($after->created_at);
        $note = $before->note !== $after->note;

        $was = $this->money($before->amount) . ' ' . $this->at($before->brand);

        if ($brand && ! $amount && ! $day && ! $note) {
            return 'Moved ' . $this->money($before->amount) . ' from ' . $this->brandName($before->brand) . ' to ' . $this->brandName($after->brand);
        }

        if ($day && ! $amount && ! $brand && ! $note) {
            return "Moved {$was} to " . $this->shortDay($after->created_at);
        }

        if ($note && ! $amount && ! $brand && ! $day) {
            return "Changed the note on {$was}";
        }

        $to = [];

        if ($amount) {
            $to[] = $this->money($after->amount);
        }

        if ($brand) {
            $to[] = ($to ? 'at ' : '') . $this->brandName($after->brand);
        }

        if ($day) {
            $to[] = ($to ? 'on ' : '') . $this->shortDay($after->created_at);
        }

        return $to === []
            ? "Changed {$was}"
            : "Changed {$was} to " . implode(' ', $to) . ($note ? ', and its note' : '');
    }

    private function brandName(?Brand $brand): string
    {
        return $brand?->name ?? 'no brand';
    }
}
