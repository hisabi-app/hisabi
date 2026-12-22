<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\Account;
use App\Domains\AI\Services\LookupService;
use App\Domains\AI\Services\PendingImports;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\StatementMatcher;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('preview_import')]
#[Title('Import a statement: first step')]
#[Description(
    'The first of two steps to import a bank or card statement. It adds nothing: it matches the statement\'s lines against what '
    . 'Hisabi already has, mostly transactions read from SMS, so the same money is never counted twice. Read the statement yourself '
    . '(a PDF, a CSV, a photo, whatever the person gives you) and send its account (by name or id, from list_accounts; required once '
    . 'the owner has an open account) and its lines, ' . ImportTool::MAX_LINES . ' at most: each with the day of the purchase '
    . '(YYYY-MM-DD: the transaction date, not the posting or value date, when the statement gives both; for a line dated only by '
    . 'posting, the purchase date its text carries), its amount and its text as written; and, when you can tell them, the brand '
    . '(merchant) in plain words and a category, as add_transaction takes them, and a note. Amounts are always positive: give '
    . 'direction "in" for a credit (money into the account) and leave it out for money out (without it, a line at an income brand, '
    . 'like a salary, is money in). A credit at a spending brand is a refund, stored negative so its category nets it; ask the person '
    . 'about refunds and reversals first. A line moving money to or from another of the owner\'s accounts (a transfer, a card payment) '
    . 'gives transfer_to or transfer_from instead of a brand: that account\'s name, or "untracked" for an account the owner doesn\'t '
    . 'track. Only the statement account\'s transactions and those on no account are matched. Each line comes back by its index (its '
    . 'place in lines, from 0) as matched (a transaction Hisabi has: the same amount, within a day, at the same brand, a side of a '
    . 'transfer for a transfer line, or read from an SMS when the line names no brand Hisabi has; with its id, and whether applying '
    . 'puts it on the statement\'s account), new (nothing like it; with the account it lands on, its direction, the brand it would be '
    . 'added at or its transfer, and whether it is ready to add) or unclear (transactions that may be it: the same amount within 3 '
    . 'days, an SMS up to 7 days before, money that moved the other way from the line\'s direction, several equally good, or a line '
    . 'that could take another\'s match; with their ids, days, amounts and brands). Show the person the new and unclear lines, then '
    . 'call apply_import with the preview_id, which works once, within ' . PendingImports::MINUTES . ' minutes. Matched and unclear '
    . 'lines are never added. A new line is not ready when it has no brand (none given, and its text matches none), names a new '
    . 'brand that would catch other merchants, or names a transfer account Hisabi can\'t find: preview it again with a better one.'
)]
// Nothing changes until apply_import, which is the step to ask about
#[IsReadOnly]
class PreviewImport extends ImportTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'account' => $schema->string()->description('The statement\'s account: its name or id, from list_accounts. Required once the owner has an open account. New lines go on it, and only its transactions and those on no account are matched.'),
            'lines' => $schema->array()
                ->items($schema->object([
                    'date' => $schema->string()->description('The day of the purchase, YYYY-MM-DD: the transaction date, not the posting or value date, when the statement gives both; for a line dated only by posting, the purchase date its text carries. Not in the future.')->required(),
                    'amount' => $schema->number()->description('How much, a positive number in the owner\'s currency, credits too.')->required(),
                    'description' => $schema->string()->description('The line\'s text, as the statement writes it.')->required(),
                    'brand' => $schema->string()->description('The brand (merchant) in plain words, like "Corner Shop", when you can tell it.'),
                    'category' => $schema->string()->description('A category name, to pick the right brand when its name (like "Others") exists in more than one category.'),
                    'note' => $schema->string()->description('A note to add with it, if any.'),
                    'direction' => $schema->string()->enum([Transaction::OUT, Transaction::IN])->description('in for a credit (money into the account), out for money out. Without it, in at an income brand and out for the rest.'),
                    'transfer_to' => $schema->string()->description('For money moved to another of the owner\'s accounts (a transfer, a card payment): that account\'s name or id, or "untracked" for an account the owner doesn\'t track. No brand then.'),
                    'transfer_from' => $schema->string()->description('For money that came from another of the owner\'s accounts: that account\'s name or id, or "untracked". No brand then.'),
                ]))
                ->min(1)
                ->max(self::MAX_LINES)
                ->description('The statement\'s lines, in its order, ' . self::MAX_LINES . ' at most; send a longer statement in parts.')
                ->required(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        // Every account, once: the statement's own, and the other side of each transfer line, are named from it
        $accounts = Account::query()->orderBy('id')->get();
        $account = $this->statementAccount($request, $accounts);
        $lines = $this->lines($request);
        $categories = Category::query()->get();
        $results = $this->classify($lines, $categories, $account, $accounts);
        $categoriesById = $categories->keyBy('id');
        $keptOff = $account ? $this->legsKeptOff($results, $account) : [];

        $counts = [StatementMatcher::MATCHED => 0, StatementMatcher::NEW => 0, StatementMatcher::UNCLEAR => 0];
        $ready = [];
        $problems = [];
        $newBrands = [];
        $answers = [];

        foreach ($results as $index => $result) {
            $counts[$result['status']]++;

            if ($result['status'] === StatementMatcher::NEW) {
                if ($result['problem'] === null) {
                    $ready[] = $index;
                } else {
                    $problems[$index] = $result['problem'];
                }

                if ($result['new_brand']) {
                    $newBrands[mb_strtolower($result['brand']->name)] ??= $this->newBrandNote($result['brand']);
                }
            }

            $answers[] = $this->answerFor($index, $lines[$index], $result, $categoriesById, $account, $keptOff);
        }

        $pending = $this->imports->hold([
            'lines' => $lines,
            'account_id' => $account?->id,
            'status' => array_map(fn (array $result) => $result['status'], $results),
            'ready' => $ready,
            'problems' => $problems,
        ], $request->user()->getAuthIdentifier(), $this->clientId($request));

        return $this->answer(array_filter([
            'preview_id' => $pending['id'],
            'expires_at' => $pending['expires_at']->toIso8601String(),
            'account' => $account?->name,
            'counts' => $counts,
            'ready_to_add' => count($ready),
            'new_brands' => $newBrands === [] ? null : array_values($newBrands),
            'lines' => $answers,
            'next' => $this->next(count($ready), $counts, $account),
        ], fn ($value) => $value !== null));
    }

    /**
     * The statement's account (open, by name or id), required once the owner has an open account: refused then with
     * the open accounts' names. Null with none, as before accounts.
     *
     * @param  Collection<int, Account>  $accounts  every account
     */
    private function statementAccount(Request $request, Collection $accounts): ?Account
    {
        $open = $accounts->filter(fn (Account $account) => ! $account->isClosed());

        if (blank($request->get('account'))) {
            if ($open->isEmpty()) {
                return null;
            }

            throw ValidationException::withMessages(['account' => 'Give the statement\'s account, by name or id: '
                . $open->pluck('name')->take(10)->join(', ', ' or ') . ($open->count() > 10 ? ' (list_accounts lists them all)' : '')
                . '. New lines go on it, and only its transactions and those on no account are matched.']);
        }

        $account = $this->accountNamed($request->get('account'), 'account', $accounts);
        $this->refuseClosed($account);

        return $account;
    }

    /**
     * The lines, checked and trimmed, by index.
     *
     * @return array<int, array{date: string, amount: float, description: string, brand: ?string, category: ?string, note: ?string}>
     */
    private function lines(Request $request): array
    {
        $request->validate([
            'lines' => ['required', 'array', 'list', 'min:1', 'max:' . self::MAX_LINES],
            'lines.*' => ['required', 'array'],
            'lines.*.date' => ['required', 'string', 'date_format:Y-m-d'],
            'lines.*.amount' => ['required', 'numeric', 'gt:0', 'max:' . AddTransaction::MAX_AMOUNT],
            'lines.*.description' => ['required', 'string', 'max:500'],
            'lines.*.brand' => ['nullable', 'string', 'max:255'],
            'lines.*.category' => ['nullable', 'string', 'max:255'],
            'lines.*.note' => ['nullable', 'string', 'max:1000'],
            'lines.*.direction' => ['nullable', Rule::in([Transaction::OUT, Transaction::IN])],
            'lines.*.transfer_to' => ['nullable', 'string', 'max:255'],
            'lines.*.transfer_from' => ['nullable', 'string', 'max:255'],
        ], [
            'lines.required' => 'Give the statement\'s lines as a list, each with date, amount and description.',
            'lines.array' => 'Give the statement\'s lines as a list, each with date, amount and description.',
            'lines.list' => 'Give the statement\'s lines as a list, each with date, amount and description.',
            'lines.min' => 'Give the statement\'s lines as a list, each with date, amount and description.',
            'lines.max' => 'At most ' . self::MAX_LINES . ' lines at a time; send a longer statement in parts.',
            'lines.*.required' => 'Line :index is empty; give it date, amount and description.',
            'lines.*.array' => 'Line :index is not an object with date, amount and description.',
            'lines.*.date.required' => 'Line :index has no date; give the day, YYYY-MM-DD, as the statement dates it.',
            'lines.*.date.string' => 'Line :index: dates must be YYYY-MM-DD, like 2026-01-31.',
            'lines.*.date.date_format' => 'Line :index: dates must be YYYY-MM-DD, like 2026-01-31.',
            'lines.*.amount.required' => 'Line :index has no amount.',
            'lines.*.amount.numeric' => 'Line :index: the amount is a positive number, like 45.5.',
            'lines.*.amount.gt' => 'Line :index: the amount is a positive number, like 45.5, credits too: spending or income comes from the brand\'s category.',
            'lines.*.amount.max' => 'Line :index: the amount is too large.',
            'lines.*.description.required' => 'Line :index has no description; give its text as the statement writes it.',
            'lines.*.description.string' => 'Line :index: the description is a text.',
            'lines.*.description.max' => 'Line :index: the description is too long; 500 characters at most.',
            'lines.*.brand.string' => 'Line :index: the brand is a name in plain words.',
            'lines.*.brand.max' => 'Line :index: the brand name is too long; 255 characters at most.',
            'lines.*.category.string' => 'Line :index: the category is a name.',
            'lines.*.category.max' => 'Line :index: the category name is too long; 255 characters at most.',
            'lines.*.note.string' => 'Line :index: the note is a text.',
            'lines.*.note.max' => 'Line :index: the note is too long; 1000 characters at most.',
            'lines.*.direction.in' => 'Line :index: the direction is out, or in for a credit.',
            'lines.*.transfer_to.string' => 'Line :index: transfer_to is an account\'s name or id, or "untracked".',
            'lines.*.transfer_to.max' => 'Line :index: transfer_to is too long.',
            'lines.*.transfer_from.string' => 'Line :index: transfer_from is an account\'s name or id, or "untracked".',
            'lines.*.transfer_from.max' => 'Line :index: transfer_from is too long.',
        ]);

        $lines = [];

        foreach ($request->get('lines') as $index => $line) {
            $this->refuseFuture($line['date'], "lines.{$index}.date", "Line {$index}: ");

            $lines[$index] = [
                'date' => $line['date'],
                'amount' => (float) $line['amount'],
                'description' => trim($line['description']),
                'brand' => self::text($line['brand'] ?? null),
                'category' => self::text($line['category'] ?? null),
                'note' => self::text($line['note'] ?? null),
                'direction' => self::text($line['direction'] ?? null),
                'transfer_to' => self::text($line['transfer_to'] ?? null),
                'transfer_from' => self::text($line['transfer_from'] ?? null),
            ];

            $lines[$index]['direction'] = $this->transferDirection($lines[$index], $index);
        }

        return $lines;
    }

    /**
     * A transfer line's direction, from its other side (to is money out, from is money in); any other line's own. Refused
     * when a transfer line gives both sides, a brand or category, or a direction the other way.
     *
     * @param  array{brand: ?string, category: ?string, direction: ?string, transfer_to: ?string, transfer_from: ?string}  $line
     */
    private function transferDirection(array $line, int $index): ?string
    {
        if ($line['transfer_to'] === null && $line['transfer_from'] === null) {
            return $line['direction'];
        }

        $key = "lines.{$index}." . ($line['transfer_to'] !== null ? 'transfer_to' : 'transfer_from');

        if ($line['transfer_to'] !== null && $line['transfer_from'] !== null) {
            throw ValidationException::withMessages([$key => "Line {$index}: give transfer_to or transfer_from, not both."]);
        }

        if ($line['brand'] !== null || $line['category'] !== null) {
            throw ValidationException::withMessages([$key => "Line {$index}: a transfer between accounts has no brand or category; leave them out, or leave out transfer_to and transfer_from for a purchase."]);
        }

        $direction = $line['transfer_to'] !== null ? Transaction::OUT : Transaction::IN;

        if ($line['direction'] !== null && $line['direction'] !== $direction) {
            throw ValidationException::withMessages([$key => "Line {$index}: transfer_to is money out and transfer_from money in; leave direction out, or give the other one."]);
        }

        return $direction;
    }

    /**
     * One line of the answer: the line as given, and what Hisabi found, with the account it lands on.
     *
     * @param  array{date: string, amount: float, description: string, direction?: ?string}  $line
     * @param  Collection<int, Category>  $categories  by id
     * @param  array<int, true>  $keptOff  matched transactions the account can't take, by id (legsKeptOff())
     * @return array<string, mixed>
     */
    private function answerFor(int $index, array $line, array $result, Collection $categories, ?Account $account, array $keptOff): array
    {
        $answer = [
            'index' => $index,
            'date' => $line['date'],
            'amount' => $line['amount'],
            'description' => $line['description'],
            'status' => $result['status'],
        ];

        if ($result['status'] === StatementMatcher::MATCHED) {
            $transaction = $result['transaction'];
            $onNone = $account !== null && $transaction->account_id === null;

            return array_filter([
                ...$answer,
                'transaction' => $this->described($transaction, $account),
                // On no account yet: apply_import puts it on the statement's
                'puts_on_account' => $onNone ? ! isset($keptOff[$transaction->id]) : null,
                'note' => $onNone && isset($keptOff[$transaction->id])
                    ? "It's one side of a transfer whose other side is on {$account->name} too, so it stays on no account."
                    : null,
            ], fn ($value) => $value !== null);
        }

        if ($result['status'] === StatementMatcher::UNCLEAR) {
            $candidates = $result['candidates'];

            return array_filter([
                ...$answer,
                'candidates' => array_map(fn (Transaction $transaction) => $this->described($transaction, $account), array_slice($candidates, 0, self::MAX_CANDIDATES)),
                'more_candidates' => count($candidates) > self::MAX_CANDIDATES ? count($candidates) - self::MAX_CANDIDATES : null,
            ], fn ($value) => $value !== null);
        }

        if ($result['problem'] !== null) {
            return [...$answer, 'ready' => false, 'problem' => $result['problem']];
        }

        $onAccount = $account === null ? [] : ['account' => $account->name];

        if ($result['transfer'] !== null) {
            $other = $result['transfer']['account']?->name ?? TransferTool::UNTRACKED;

            return [
                ...$answer,
                'ready' => true,
                ...$onAccount,
                'direction' => $result['transfer']['direction'],
                // Linked to the side waiting there with the same amount within 4 days, or that side made
                'transfer' => [$result['transfer']['direction'] === Transaction::OUT ? 'to' : 'from' => $other],
            ];
        }

        /** @var Brand $brand */
        $brand = $result['brand'];
        // A new brand has no category yet (and an existing one may not have one either), so it would count in no total
        $category = $brand->category_id !== null ? $categories->get((int) $brand->category_id) : null;
        $direction = self::directionOf($line, $category);

        return array_filter([
            ...$answer,
            'ready' => true,
            ...$onAccount,
            'direction' => $direction,
            'brand' => $brand->name,
            'new_brand' => $result['new_brand'],
            'category' => $category?->name,
            'type' => $category ? (array_search($category->type, LookupService::TYPES, true) ?: null) : null,
            // Money the other way for its brand's kind: stored negative, so the category nets it
            'refund' => $category !== null && $direction !== Transaction::directionFor($category->type) ? true : null,
        ], fn ($value) => $value !== null);
    }

    private function next(int $ready, array $counts, ?Account $account): string
    {
        $unclear = $counts[StatementMatcher::UNCLEAR] > 0
            ? ' Ask the person about each unclear line: if one is really missing, add it with add_transaction once they say so.'
            : '';
        $onAccount = $account !== null && $counts[StatementMatcher::MATCHED] > 0
            ? " apply_import also puts the matched transactions on no account on {$account->name}."
            : '';

        if ($ready === 0) {
            return 'Nothing to add: every line is matched, unclear or not ready.' . $onAccount . $unclear;
        }

        return 'Nothing is added yet. Show the person the new lines (and how many matched), then, once they agree, call apply_import '
            . 'with this preview_id: it adds every new line that is ready, or only the indexes you give'
            . ($account !== null ? ", on {$account->name}" : '') . '. It works once, within '
            . PendingImports::MINUTES . ' minutes. Matched and unclear lines are never added.' . $onAccount . $unclear;
    }

    private static function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === '' ? null : $value;
    }
}
