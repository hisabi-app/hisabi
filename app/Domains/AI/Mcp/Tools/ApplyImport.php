<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\PendingImports;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\StatementMatcher;
use App\Domains\Transaction\Services\TransactionService;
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
    . 'default, or only the indexes given in lines. Matched and unclear lines are never added. Each line is matched again first, '
    . 'so one an SMS (or anything else) added since the preview is skipped, and the answer says which lines were skipped and why. '
    . 'Call it once the person has seen the preview. The preview id works once, within ' . PendingImports::MINUTES . ' minutes, and '
    . 'only for the app that asked for it. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class ApplyImport extends ImportTool
{
    public function __construct(
        ChangeLog $changes,
        StatementMatcher $statements,
        PendingImports $imports,
        private readonly TransactionService $transactions,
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

        // One import at a time, so two previews of one statement can't both add its lines before either sees the other's
        $lock = Cache::lock('mcp-import:applying', 120);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['preview_id' => 'Another import is being added right now. Try again in a moment; this preview_id still works.']);
        }

        try {
            $preview = $this->imports->take($id, $userId, $clientId) ?? $this->unknown();

            $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), fn (ChangeRecorder $change) => $this->add($preview['lines'], $chosen, $change));
        } finally {
            $lock->release();
        }

        $skipped = collect([...$leftOut, ...$result['skipped']])->sortBy('index')->values()->all();

        return $this->answer(array_filter([
            'added' => $result['added'],
            'new_brands' => $result['new_brands'] === [] ? null : $result['new_brands'],
            'skipped' => $skipped === [] ? null : $skipped,
            'change' => $this->change($result['group'], $result['summary']),
            'nothing_added' => $result['group'] === null ? 'Nothing was added.' : null,
        ], fn ($value) => $value !== null));
    }

    /**
     * Matches the lines again, then adds each chosen one that's still new, in order, at its brand: a brand
     * the app named that nothing matches is made then, as add_transaction makes it.
     *
     * @param  array<int, array{date: string, amount: float, description: string, brand: ?string, category: ?string, note: ?string}>  $lines
     * @param  array<int, int>  $chosen
     * @return array{added: array<int, array<string, mixed>>, skipped: array<int, array{index: int, reason: string}>, new_brands: array<int, string>, summary: string, group: ?string}
     */
    private function add(array $lines, array $chosen, ChangeRecorder $change): array
    {
        $added = [];
        $skipped = [];
        $newBrands = [];

        if ($chosen === []) {
            return ['added' => [], 'skipped' => [], 'new_brands' => [], 'summary' => '', 'group' => null];
        }

        $categories = Category::query()->get();
        $categoriesById = $categories->keyBy('id');
        // Every line, not only the chosen ones, so each pairs with the transaction it did in the preview
        $now = $this->classify($lines, $categories, withBrands: false);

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

            [[$brand, $isNew], $problem] = $this->brandFor($line, $result['category'], $categories);

            if ($brand === null) {
                $skipped[] = ['index' => $index, 'reason' => $problem];

                continue;
            }

            if ($isNew) {
                $change->created($brand);
                $newBrands[] = $this->newBrandNote($brand);
            }

            // The brand's category is at hand, so the direction costs no query per line
            $category = $brand->category_id !== null ? $categoriesById->get((int) $brand->category_id) : null;
            $transaction = $this->transactions->create(
                amount: $line['amount'],
                brandId: $brand->id,
                createdAt: $line['date'],
                note: $line['note'],
                direction: Transaction::directionFor($category?->type),
            );
            $change->created($transaction);
            $transaction->setRelation('brand', $brand->setRelation('category', $category));

            $added[] = ['index' => $index, 'transaction' => $this->row($transaction)];
        }

        $count = count($added);

        return [
            'added' => $added,
            'skipped' => $skipped,
            'new_brands' => $newBrands,
            'summary' => "Imported {$count} " . Str::plural('transaction', $count) . ' from a statement',
            'group' => $change->group(),
        ];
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
