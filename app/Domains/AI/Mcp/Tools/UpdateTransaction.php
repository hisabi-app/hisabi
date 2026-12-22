<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Concerns\RecordsBalanceChecks;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Brand\Models\Brand;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\TransactionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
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
    'Changes a transaction\'s amount, brand, day, category, note, account or direction, by its id (find_transactions gives ids); what '
    . 'isn\'t given stays as it is, an empty note clears it, and the account "none" takes it off its account. For a hand-made transaction '
    . '(none made from a bank SMS), moving it to a brand of the other kind (income, or the rest) that has a category turns its direction '
    . 'too, unless direction is given; an SMS\'s direction is the bank\'s own fact and never follows the brand, and a brand without a '
    . 'category (new, or not yet assigned) can\'t say which way the money moved. The brand is matched like an SMS merchant, or made new without a category, as in '
    . 'add_transaction: a new name too short, wildcard-shaped, or close enough to an existing brand to later catch unrelated SMS '
    . 'merchants is refused instead. Give category with brand when its name (like "Others") exists in more than one category, so '
    . 'Hisabi knows which one; category alone, with no brand, is refused. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class UpdateTransaction extends WriteTool
{
    use RecordsBalanceChecks;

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
            'account' => $schema->string()->description('The account it moved on: its name or id (list_accounts), or "none" to take it off its account. Open accounts only, besides the one it\'s on.'),
            'direction' => $schema->string()->enum([Transaction::OUT, Transaction::IN])->description('Which way the money moved on its account: out or in. Spending or income still comes from the brand\'s category.'),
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
            'direction' => ['nullable', Rule::in([Transaction::OUT, Transaction::IN])],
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
            'direction.in' => 'The direction is out or in.',
        ]);

        $id = (int) $request->get('id');
        $amount = filled($request->get('amount')) ? (float) $request->get('amount') : null;
        $name = filled($request->get('brand')) ? trim($request->string('brand')->value()) : null;
        $date = $this->day($request);
        // Not given (or null) leaves the note; an empty one clears it, as in the app
        $note = $request->get('note') !== null ? $request->string('note')->trim()->value() : null;
        $category = $this->category($request);
        $direction = $request->string('direction')->value() ?: null;
        // Given: an account, or none to take it off its account
        $given = $request->get('account');
        $changeAccount = filled($given);
        $account = $changeAccount && ! (is_string($given) && strtolower(trim($given)) === AskTool::NO_ACCOUNT)
            ? $this->accountNamed($given)
            : null;

        if ($category && $name === null) {
            throw ValidationException::withMessages(['brand' => 'Give the brand with the category.']);
        }

        if ($amount === null && $name === null && $date === null && $note === null && ! $changeAccount && $direction === null) {
            throw ValidationException::withMessages(['id' => 'Give at least one of amount, brand, date, note, account or direction to change.']);
        }

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($id, $amount, $name, $date, $category, $note, $changeAccount, $account, $direction) {
            $transaction = Transaction::query()->with(['brand.category', 'account'])->find($id)
                ?? throw ValidationException::withMessages(['id' => "No transaction has id {$id}. find_transactions gives the ids."]);
            $before = $transaction->getAttributes();

            // Its other side moves with it, and it has no brand of its own
            if ($transaction->isLeg()) {
                throw ValidationException::withMessages(['id' => 'This is one side of a transfer between your accounts, which has no brand '
                    . 'and is changed as a whole: unlink_transfer gives both sides back as ordinary transactions, and delete_transfer deletes it.']);
            }

            if ($account) {
                // The account it's on already stays allowed after it closes
                $this->refuseClosed($account, 'account', $transaction->account_id === null ? null : (int) $transaction->account_id);
            }

            [$brand, $isNew] = $name !== null ? $this->brandNamed($name, $category) : [null, false];

            if ($isNew) {
                $change->created($brand);
            }

            // Only a hand-made transaction (no stored SMS: the bank's own direction never follows the brand) moved to a
            // categorized brand of the other kind (income, or the rest) takes that kind's direction, unless given or set
            // otherwise. "Set otherwise" is read from movesIn(), the money's real direction, not the raw stored field:
            // a refund (money moved the opposite way from its old brand's own kind) keeps being a refund on the new
            // brand instead of following it, even though it's stored with the old brand's own direction (B5).
            $newCategoryType = $brand?->loadMissing('category')->category?->type;
            $oldBrandMovesIn = Transaction::directionFor($transaction->brand?->category?->type) === Transaction::IN;
            if (
                $brand && $direction === null && $newCategoryType !== null
                && ! Sms::query()->where('transaction_id', $id)->exists()
                && $transaction->movesIn() === $oldBrandMovesIn
            ) {
                $direction = Transaction::directionFor($newCategoryType);
            }

            // Moved to another account, the balance its SMS carries goes with it (or goes): recorded so undo puts it back
            $checks = $this->smsChecksOf([$id]);

            $updated = $this->transactions->update(
                $id,
                amount: $amount,
                brandId: $brand?->id,
                // The same day again keeps the time it has (an SMS's), which the date alone would set to midnight
                createdAt: $date !== null && $date !== $transaction->created_at->format('Y-m-d') ? $date : null,
                note: $note,
                accountId: $account?->id,
                direction: $direction,
                changeAccount: $changeAccount,
            );
            $change->updated($updated, $before);
            $this->recordSmsChecks($change, $checks, [$id]);
            $updated->setRelation('brand', ($brand ?? $transaction->brand)?->loadMissing('category'))
                ->setRelation('account', $changeAccount ? $account : $transaction->account);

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
     * What changed, in a few words, read off movesIn() (the money's real direction) and the amounts' size rather
     * than the raw stored fields: a refund (B5) is stored with the brand's own direction and a negative amount,
     * so a summary built from the raw fields would call a direction change an amount change, or print a signed
     * amount back at the owner where every other amount here is positive.
     */
    private function summary(Transaction $before, Transaction $after): string
    {
        $amount = abs(abs($before->amount) - abs($after->amount)) >= 0.0005;
        $brand = (int) $before->brand_id !== (int) $after->brand_id;
        $day = ! $before->created_at->isSameDay($after->created_at);
        $note = $before->note !== $after->note;
        $account = $before->account_id != $after->account_id;
        $direction = $before->movesIn() !== $after->movesIn();
        $only = fn (bool $changed) => $changed && count(array_filter([$amount, $brand, $day, $note, $account, $direction])) === 1;

        $was = $this->money(abs($before->amount)) . ' ' . $this->at($before->brand);

        if ($only($brand)) {
            return 'Moved ' . $this->money(abs($before->amount)) . ' from ' . $this->brandName($before->brand) . ' to ' . $this->brandName($after->brand);
        }

        if ($only($day)) {
            return "Moved {$was} to " . $this->shortDay($after->created_at);
        }

        if ($only($note)) {
            return "Changed the note on {$was}";
        }

        if ($only($account)) {
            return $after->account ? "Put {$was} on {$after->account->name}" : "Took {$was} off {$before->account?->name}";
        }

        if ($only($direction)) {
            return "Changed {$was} to money " . ($after->movesIn() ? 'in' : 'out');
        }

        $to = [];

        if ($amount) {
            $to[] = $this->money(abs($after->amount));
        }

        if ($brand) {
            $to[] = ($to ? 'at ' : '') . $this->brandName($after->brand);
        }

        if ($day) {
            $to[] = ($to ? 'on ' : '') . $this->shortDay($after->created_at);
        }

        $also = array_keys(array_filter(['note' => $note, 'account' => $account, 'direction' => $direction]));

        return $to === []
            ? "Changed {$was}"
            : "Changed {$was} to " . implode(' ', $to) . ($also === [] ? '' : ', and its ' . implode(' and ', $also));
    }

    private function brandName(?Brand $brand): string
    {
        return $brand?->name ?? 'no brand';
    }
}
