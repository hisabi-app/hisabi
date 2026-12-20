<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\LookupService;
use App\Domains\AI\Services\PendingImports;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\StatementMatcher;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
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
    . '(a PDF, a CSV, a photo, whatever the person gives you) and send its lines, ' . ImportTool::MAX_LINES . ' at most: each with the '
    . 'day of the purchase (YYYY-MM-DD: the transaction date, not the posting or value date, when the statement gives both; for a '
    . 'line dated only by posting, the purchase date its text carries), its amount and its text as written; and, when you can tell '
    . 'them, the brand (merchant) in plain words and a category, as add_transaction takes them, and a note. Amounts are always '
    . 'positive, credits too: whether a line is spending or income comes from its brand\'s category, so a salary needs a brand in an '
    . 'income category. Refunds and reversals are the person\'s call: ask them whether to leave a refund and its purchase out, or how '
    . 'to record it, since a refund sent at a shop\'s brand would count as more spending. Each line comes back by its index (its '
    . 'place in lines, from 0) as matched (a transaction Hisabi has: the same amount, within a day, at the same brand, or read from '
    . 'an SMS when the line names no brand Hisabi has; with its id), new (nothing like it; with the brand it would be added at, and '
    . 'whether it is ready to add) or unclear (transactions that may be it: the same amount within 3 days, an SMS up to 7 days '
    . 'before, several equally good, or a line that could take another\'s match; with their ids, days, amounts and brands). Show the '
    . 'person the new and unclear lines, then call apply_import with the preview_id, which works once, within '
    . PendingImports::MINUTES . ' minutes. Matched and unclear lines are never '
    . 'added. A new line is not ready when it has no brand (none given, and its text matches none) or names a new brand that would '
    . 'catch other merchants: preview it again with a better brand.'
)]
// Nothing changes until apply_import, which is the step to ask about
#[IsReadOnly]
class PreviewImport extends ImportTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'lines' => $schema->array()
                ->items($schema->object([
                    'date' => $schema->string()->description('The day of the purchase, YYYY-MM-DD: the transaction date, not the posting or value date, when the statement gives both; for a line dated only by posting, the purchase date its text carries. Not in the future.')->required(),
                    'amount' => $schema->number()->description('How much, a positive number in the owner\'s currency, credits too.')->required(),
                    'description' => $schema->string()->description('The line\'s text, as the statement writes it.')->required(),
                    'brand' => $schema->string()->description('The brand (merchant) in plain words, like "Corner Shop", when you can tell it.'),
                    'category' => $schema->string()->description('A category name, to pick the right brand when its name (like "Others") exists in more than one category.'),
                    'note' => $schema->string()->description('A note to add with it, if any.'),
                ]))
                ->min(1)
                ->max(self::MAX_LINES)
                ->description('The statement\'s lines, in its order, ' . self::MAX_LINES . ' at most; send a longer statement in parts.')
                ->required(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $lines = $this->lines($request);
        $categories = Category::query()->get();
        $results = $this->classify($lines, $categories);
        $categoriesById = $categories->keyBy('id');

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

            $answers[] = $this->answerFor($index, $lines[$index], $result, $categoriesById);
        }

        $pending = $this->imports->hold([
            'lines' => $lines,
            'status' => array_map(fn (array $result) => $result['status'], $results),
            'ready' => $ready,
            'problems' => $problems,
        ], $request->user()->getAuthIdentifier(), $this->clientId($request));

        return $this->answer(array_filter([
            'preview_id' => $pending['id'],
            'expires_at' => $pending['expires_at']->toIso8601String(),
            'counts' => $counts,
            'ready_to_add' => count($ready),
            'new_brands' => $newBrands === [] ? null : array_values($newBrands),
            'lines' => $answers,
            'next' => $this->next(count($ready), $counts),
        ], fn ($value) => $value !== null));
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
            ];
        }

        return $lines;
    }

    /**
     * One line of the answer: the line as given, and what Hisabi found.
     *
     * @param  array{date: string, amount: float, description: string}  $line
     * @param  Collection<int, Category>  $categories  by id
     * @return array<string, mixed>
     */
    private function answerFor(int $index, array $line, array $result, Collection $categories): array
    {
        $answer = [
            'index' => $index,
            'date' => $line['date'],
            'amount' => $line['amount'],
            'description' => $line['description'],
            'status' => $result['status'],
        ];

        if ($result['status'] === StatementMatcher::MATCHED) {
            return [...$answer, 'transaction' => $this->described($result['transaction'])];
        }

        if ($result['status'] === StatementMatcher::UNCLEAR) {
            $candidates = $result['candidates'];

            return array_filter([
                ...$answer,
                'candidates' => array_map(fn (Transaction $transaction) => $this->described($transaction), array_slice($candidates, 0, self::MAX_CANDIDATES)),
                'more_candidates' => count($candidates) > self::MAX_CANDIDATES ? count($candidates) - self::MAX_CANDIDATES : null,
            ], fn ($value) => $value !== null);
        }

        if ($result['problem'] !== null) {
            return [...$answer, 'ready' => false, 'problem' => $result['problem']];
        }

        /** @var Brand $brand */
        $brand = $result['brand'];
        // A new brand has no category yet (and an existing one may not have one either), so it would count in no total
        $category = $brand->category_id !== null ? $categories->get((int) $brand->category_id) : null;

        return [
            ...$answer,
            'ready' => true,
            'brand' => $brand->name,
            'new_brand' => $result['new_brand'],
            'category' => $category?->name,
            'type' => $category ? (array_search($category->type, LookupService::TYPES, true) ?: null) : null,
        ];
    }

    private function next(int $ready, array $counts): string
    {
        $unclear = $counts[StatementMatcher::UNCLEAR] > 0
            ? ' Ask the person about each unclear line: if one is really missing, add it with add_transaction once they say so.'
            : '';

        if ($ready === 0) {
            return 'Nothing to add: every line is matched, unclear or not ready.' . $unclear;
        }

        return 'Nothing is added yet. Show the person the new lines (and how many matched), then, once they agree, call apply_import '
            . 'with this preview_id: it adds every new line that is ready, or only the indexes you give. It works once, within '
            . PendingImports::MINUTES . ' minutes. Matched and unclear lines are never added.' . $unclear;
    }

    private static function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === '' ? null : $value;
    }
}
