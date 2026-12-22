<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\Account;
use App\Domains\AI\Mcp\Tools\Concerns\RecordsBalanceChecks;
use App\Domains\AI\Mcp\Tools\Concerns\RecordsTransfers;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\PendingImports;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\StatementMatcher;
use App\Domains\Transaction\Services\TransactionService;
use App\Domains\Transfer\Services\TransferService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('apply_import')]
#[Title('Import a statement: add the new lines')]
#[Description(
    'Adds the new lines of a statement preview_import matched, by its preview_id, as one change: every new line that is ready by '
    . 'default, or only the indexes given in lines, on the statement\'s account, each in its direction (a credit at a spending brand '
    . 'is a refund), and a transfer line as a side of a transfer (linked to the side waiting on the other account, or that side made '
    . 'there). Matched and unclear lines are never added; matched transactions on no account are put on the statement\'s account. '
    . 'Each line is matched again first, so one an SMS (or anything else) added since the preview is skipped, and the answer says '
    . 'which lines were skipped and why. Call it once the person has seen the preview. The preview id works once, within '
    . PendingImports::MINUTES . ' minutes, and only for the app that asked for it. The change is logged and can be undone with '
    . 'undo_change.'
)]
#[IsDestructive(false)]
class ApplyImport extends ImportTool
{
    use RecordsBalanceChecks;
    use RecordsTransfers;

    public function __construct(
        ChangeLog $changes,
        StatementMatcher $statements,
        PendingImports $imports,
        private readonly TransactionService $transactions,
        private readonly TransferService $transfers,
    ) {
        parent::__construct($changes, $statements, $imports);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'preview_id' => $schema->string()->description('The preview_id preview_import answered with.')->required(),
            'lines' => $schema->array()
                ->items($schema->integer())
                ->description('The indexes of the new lines to add, from the preview. Every new line that is ready by default.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate([
            'preview_id' => ['required', 'string'],
            'lines' => ['nullable', 'array', 'list', 'min:1', 'max:' . self::MAX_LINES],
            'lines.*' => ['integer', 'min:0', 'distinct'],
        ], [
            'preview_id.required' => 'Give the preview_id preview_import answered with.',
            'preview_id.string' => 'Give the preview_id preview_import answered with.',
            'lines.array' => 'Give the indexes of the new lines to add as a list, or leave lines out to add every new line that is ready.',
            'lines.list' => 'Give the indexes of the new lines to add as a list, or leave lines out to add every new line that is ready.',
            'lines.min' => 'Give the indexes of the new lines to add as a list, or leave lines out to add every new line that is ready.',
            'lines.max' => 'At most ' . self::MAX_LINES . ' lines.',
            'lines.*.integer' => 'Each line is an index from the preview, a whole number.',
            'lines.*.min' => 'Each line is an index from the preview, a whole number.',
            'lines.*.distinct' => 'Line :input is given twice.',
        ]);

        $id = $request->string('preview_id')->trim()->value();
        $userId = $request->user()->getAuthIdentifier();
        $clientId = $this->clientId($request);

        // Read first, without taking it, so asking for the wrong lines leaves the preview to try again
        $preview = $this->imports->find($id, $userId, $clientId) ?? $this->unknown();
        [$chosen, $leftOut] = $this->chosen($request->get('lines'), $preview);
        $account = $this->previewAccount($preview);

        // One import at a time, so two previews of one statement can't both add its lines before either sees the other's
        $lock = Cache::lock('mcp-import:applying', 120);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['preview_id' => 'Another import is being added right now. Try again in a moment; this preview_id still works.']);
        }

        try {
            $preview = $this->imports->take($id, $userId, $clientId) ?? $this->unknown();

            $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), fn (ChangeRecorder $change) => $this->add($preview['lines'], $chosen, $account, $change));
        } finally {
            $lock->release();
        }

        $skipped = collect([...$leftOut, ...$result['skipped']])->sortBy('index')->values()->all();

        return $this->answer(array_filter([
            'account' => $account?->name,
            'added' => $result['added'],
            'put_on_account' => $result['put_on_account'] === [] ? null : $result['put_on_account'],
            'new_brands' => $result['new_brands'] === [] ? null : $result['new_brands'],
            'skipped' => $skipped === [] ? null : $skipped,
            'change' => $this->change($result['group'], $result['summary']),
            'nothing_added' => $result['group'] === null ? 'Nothing was added.' : null,
        ], fn ($value) => $value !== null));
    }

    /**
     * Matches the lines again, puts the matched transactions on no account on the statement's $account, then adds
     * each chosen line that's still new, in order, on it: at its brand (one the app named that nothing matches is made
     * then, as add_transaction makes it), in its direction, or a transfer line as a side of a transfer.
     *
     * @param  array<int, array{date: string, amount: float, description: string, brand: ?string, category: ?string, note: ?string, direction?: ?string, transfer_to?: ?string, transfer_from?: ?string}>  $lines
     * @param  array<int, int>  $chosen
     * @return array{added: array<int, array<string, mixed>>, put_on_account: array<int, array{index: int, transaction_id: int}>, skipped: array<int, array{index: int, reason: string}>, new_brands: array<int, string>, summary: string, group: ?string}
     */
    private function add(array $lines, array $chosen, ?Account $account, ChangeRecorder $change): array
    {
        $added = [];
        $skipped = [];
        $newBrands = [];

        if ($chosen === [] && $account === null) {
            return ['added' => [], 'put_on_account' => [], 'skipped' => [], 'new_brands' => [], 'summary' => '', 'group' => null];
        }

        $categories = Category::query()->get();
        $categoriesById = $categories->keyBy('id');
        // Every line, not only the chosen ones, so each pairs with the transaction it did in the preview
        $now = $this->classify($lines, $categories, $account, Account::query()->orderBy('id')->get(), withBrands: false);
        $putOn = $account ? $this->putOnAccount($now, $account, $change) : [];

        foreach ($chosen as $index) {
            $line = $lines[$index];
            $result = $now[$index];

            if ($reason = $this->noLongerNew($result)) {
                $skipped[] = ['index' => $index, 'reason' => $reason];

                continue;
            }

            if ($result['problem'] !== null) {
                $skipped[] = ['index' => $index, 'reason' => $result['problem']];

                continue;
            }

            if ($result['transfer'] !== null) {
                $added[] = ['index' => $index, 'transaction' => $this->row($this->addTransferLine($line, $result['transfer'], $account, $change))];

                continue;
            }

            [[$brand, $isNew], $problem] = $this->brandFor($line, $result['category'], $categories);

            if ($brand === null) {
                $skipped[] = ['index' => $index, 'reason' => $problem];

                continue;
            }

            if ($isNew) {
                $change->created($brand);
                $newBrands[] = $this->newBrandNote($brand);
            }

            // The brand's category is at hand, so the direction costs no query per line; a credit at a spending brand
            // is shaped into a refund by the service
            $category = $brand->category_id !== null ? $categoriesById->get((int) $brand->category_id) : null;
            $transaction = $this->transactions->create(
                amount: $line['amount'],
                brandId: $brand->id,
                createdAt: $line['date'],
                note: $line['note'],
                accountId: $account?->id,
                direction: self::directionOf($line, $category),
            );
            $change->created($transaction);
            $transaction->setRelation('brand', $brand->setRelation('category', $category))->setRelation('account', $account);

            $added[] = ['index' => $index, 'transaction' => $this->row($transaction)];
        }

        return [
            'added' => $added,
            'put_on_account' => $putOn,
            'skipped' => $skipped,
            'new_brands' => $newBrands,
            'summary' => self::summary(count($added), count($putOn), $account),
            'group' => $change->group(),
        ];
    }

    /**
     * Puts the matched transactions on no account on the statement's account, through TransactionService (which reads
     * each one's direction from its SMS's template, as moving them in Hisabi does), and records what moved: the
     * account, each direction that changed and the updated_at the UPDATE stamped, so undo takes them off again exactly.
     * A side of a transfer whose other side is on that account stays off (legsKeptOff()).
     *
     * @param  array<int, array{status: string, transaction: ?Transaction}>  $results
     * @return array<int, array{index: int, transaction_id: int}>
     */
    private function putOnAccount(array $results, Account $account, ChangeRecorder $change): array
    {
        $keptOff = $this->legsKeptOff($results, $account);
        $moving = collect($results)
            ->filter(fn (array $result) => $result['status'] === StatementMatcher::MATCHED
                && $result['transaction']->account_id === null
                && ! isset($keptOff[$result['transaction']->id]))
            ->map(fn (array $result, int $index) => ['index' => $index, 'transaction_id' => $result['transaction']->id])
            ->values();

        if ($moving->isEmpty()) {
            return [];
        }

        $ids = $moving->pluck('transaction_id')->all();
        $directions = Transaction::query()->whereKey($ids)->whereNull('account_id')->pluck('direction', 'id')->all();
        $stamps = $this->stamps(Transaction::class, 'id', array_keys($directions));
        $checks = $this->smsChecksOf(array_keys($directions));

        $this->transactions->changeAccount(array_keys($directions), $account->id);

        $change->columnChanged(Transaction::class, 'account_id', array_fill_keys(array_keys($directions), null), $account->id);
        $now = Transaction::query()->whereKey(array_keys($directions))->pluck('direction', 'id');
        foreach ($now->groupBy(fn (string $direction) => $direction, true) as $direction => $group) {
            $was = array_filter(array_intersect_key($directions, $group->all()), fn (string $old) => $old !== $direction);
            $change->columnChanged(Transaction::class, 'direction', $was, $direction);
        }
        $this->recordStamps($change, Transaction::class, $stamps);
        // The balances their SMS carry, read now they're on the account
        $this->recordSmsChecks($change, $checks, array_keys($directions));

        return $moving->filter(fn (array $move) => isset($directions[$move['transaction_id']]))->values()->all();
    }

    /**
     * A transfer line, through TransferService: its side on the statement's account, then linked to the side waiting
     * on the other account (the same amount within 4 days) or that side made there, or one-sided for untracked.
     *
     * @param  array{date: string, amount: float, note: ?string}  $line
     * @param  array{account: ?Account, direction: string}  $transfer
     */
    private function addTransferLine(array $line, array $transfer, Account $account, ChangeRecorder $change): Transaction
    {
        $leg = $this->transfers->addLeg($account->id, $transfer['direction'], $line['amount'], $line['date'], $line['note']);
        $this->transfers->settle($leg->id, accountId: $transfer['account']?->id, untracked: $transfer['account'] === null);

        $change->created($leg);
        // A side made for it there is newer than the leg; one that was waiting there is older, and stays when undone
        $this->recordNewTransfer($change, $leg, $leg->id);

        return $leg->setRelation('account', $account);
    }

    // "Imported 3 transactions from a statement on Everyday, and put 5 already in Hisabi on it"
    private static function summary(int $added, int $putOn, ?Account $account): string
    {
        $imported = "Imported {$added} " . Str::plural('transaction', $added) . ' from a statement';

        if ($account === null) {
            return $imported;
        }

        $put = $putOn . ' ' . Str::plural('transaction', $putOn);

        return match (true) {
            $added > 0 && $putOn > 0 => "{$imported} on {$account->name}, and put {$putOn} already in Hisabi on it",
            $added > 0 => "{$imported} on {$account->name}",
            default => "Put {$put} from a statement on {$account->name}",
        };
    }

    /**
     * The statement's account the preview was made for, or null for one made without; refused when it's been deleted or
     * closed since.
     *
     * @param  array<string, mixed>  $preview
     */
    private function previewAccount(array $preview): ?Account
    {
        if (($preview['account_id'] ?? null) === null) {
            return null;
        }

        $account = Account::query()->find($preview['account_id'])
            ?? throw ValidationException::withMessages(['preview_id' => 'The statement\'s account has been deleted since the preview. Nothing was added; call preview_import again.']);

        if ($account->isClosed()) {
            throw ValidationException::withMessages(['preview_id' => "{$account->name} was closed since the preview. Nothing was added; give an open account to preview_import."]);
        }

        return $account;
    }

    /**
     * The brand to add a line at, and whether it's new: the brand the app named, as add_transaction takes it
     * (made new when nothing matches and the name is safe), or else the brand the statement's text matches.
     *
     * @param  array{description: string, brand: ?string}  $line
     * @param  Collection<int, Category>  $categories
     * @return array{0: array{0: ?Brand, 1: bool}, 1: ?string} the brand and whether it's new, or why there's none
     */
    private function brandFor(array $line, ?Category $category, Collection $categories): array
    {
        if ($line['brand'] !== null) {
            [$named, $problem] = self::quietly(fn () => $this->brandNamed($line['brand'], $category));

            return [$named ?? [null, false], $problem];
        }

        [$brand, $problem] = self::quietly(fn () => $this->existingBrandNamed($line['description'], $category, app(BrandMatcher::class)->all(), $categories));

        return [[$brand, false], $problem ?? ($brand ? null : self::NEEDS_A_BRAND)];
    }

    // Why a line the preview found new isn't any more: something added since may be the same money
    private function noLongerNew(array $result): ?string
    {
        return match ($result['status']) {
            StatementMatcher::MATCHED => 'Matched since the preview: transaction ' . $result['transaction']->id . ' (' . $this->describe($result['transaction'])
                . ') is the same money, likely from an SMS that came in meanwhile.',
            StatementMatcher::UNCLEAR => 'Unclear since the preview: transaction ' . collect($result['candidates'])
                ->take(self::MAX_CANDIDATES)
                ->map(fn (Transaction $transaction) => $transaction->id . ' (' . $this->describe($transaction) . ')')
                ->join(', ', ' or ') . ' may be the same money now. Ask the person.',
            default => null,
        };
    }

    /**
     * The lines to add, by index in order, and the new lines left out (not ready, when none were named), with why.
     * Refused, leaving the preview to try again, for an index the preview doesn't have or that wasn't new.
     *
     * @param  ?array<int, int>  $asked
     * @param  array{lines: array<int, mixed>, status: array<int, string>, ready: array<int, int>, problems: array<int, string>}  $preview
     * @return array{0: array<int, int>, 1: array<int, array{index: int, reason: string}>}
     */
    private function chosen(?array $asked, array $preview): array
    {
        if ($asked === null) {
            $leftOut = collect($preview['problems'])->map(fn (string $problem, int $index) => ['index' => $index, 'reason' => $problem])->values()->all();

            return [$preview['ready'], $leftOut];
        }

        $last = count($preview['lines']) - 1;
        $chosen = array_map('intval', $asked);
        sort($chosen);

        foreach ($chosen as $index) {
            $status = $preview['status'][$index] ?? null;

            if ($status === null) {
                throw ValidationException::withMessages(['lines' => "That preview has no line {$index}; its lines are 0 to {$last}."]);
            }

            if ($status !== StatementMatcher::NEW) {
                throw ValidationException::withMessages(['lines' => "Line {$index} was {$status} in the preview, and matched and unclear lines are never added. "
                    . 'Nothing was added; this preview_id still works.']);
            }
        }

        return [$chosen, []];
    }

    private function unknown(): never
    {
        throw ValidationException::withMessages(['preview_id' => 'That preview_id is unknown, has expired (previews last ' . PendingImports::MINUTES
            . ' minutes), or was applied already. Nothing was added; call preview_import again for a new one.']);
    }
}
