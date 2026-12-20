<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Contracts\ConfirmsDelete;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\PendingDeletes;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandService;
use App\Domains\Category\Services\CategoryService;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('merge_brands')]
#[Title('Merge brands: first step')]
#[Description(
    'The first of two steps to fold brands into one, such as one merchant\'s branches ("EPPCO SITE 1063", "EPPCO SITE 2000") into '
    . 'the brand to keep ("Eppco"). Give the brand to keep (keep_id, or keep by name) and the ones to fold in (ids and/or brands). '
    . 'It changes nothing: it answers with what would happen (the transactions that move to the kept brand, the brands removed, and '
    . 'the names and aliases the kept brand takes on, so their SMS keep landing on it) and a confirmation id. Ask the person; only if '
    . 'they agree, call confirm_delete with that id. Moved transactions take the kept brand\'s category. A category\'s "Others" brand '
    . 'is never merged. The id works once, within ' . PendingDeletes::MINUTES . ' minutes.'
)]
// Nothing changes until confirm_delete, which is the step an app should ask about
#[IsReadOnly]
class MergeBrands extends TidyTool implements ConfirmsDelete
{
    public const KIND = 'merge';

    public function __construct(ChangeLog $changes, BrandService $brands, CategoryService $categories, private readonly PendingDeletes $deletes)
    {
        parent::__construct($changes, $brands, $categories);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'keep_id' => $schema->integer()->description('The id of the brand to keep, from list_brands. Or give keep instead.'),
            'keep' => $schema->string()->description('The name of the brand to keep, when no keep_id is given.'),
            'ids' => $schema->array()->items($schema->integer())->description('Ids of the brands to fold into it, from list_brands.'),
            'brands' => $schema->array()->items($schema->string())->description('Names of the brands to fold into it, when no ids are given (or as well).'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $keep = $this->brandFrom($request, 'keep_id', 'keep')->loadCount('transactions');
        $others = $this->brandsFrom($request);

        if ($others->isEmpty()) {
            throw ValidationException::withMessages(['brands' => "Give the brands to fold into {$keep->name}, by id (ids) or name (brands)."]);
        }

        $others = Brand::query()->with('category')->withCount('transactions')->whereKey($others->pluck('id'))->orderBy('id')->get();
        $preview = $this->tryMerge($keep, $others);

        $what = $this->describeMerge($keep, $others);
        $pending = $this->deletes->hold(self::KIND, $keep->id, $what, $request->user()->getAuthIdentifier(), $this->clientId($request), [
            'ids' => $others->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ]);

        return $this->answer([
            'would_merge' => $what,
            'keep' => $this->brandRow($keep),
            'remove' => $others->map(fn (Brand $brand) => $this->brandRow($brand))->all(),
            'transactions_moving' => (int) $others->sum('transactions_count'),
            'adds_aliases' => $preview['added_aliases'],
            'confirmation_id' => $pending['id'],
            'expires_at' => $pending['expires_at']->toIso8601String(),
            'next' => 'Nothing is merged yet. Ask the person whether to merge ' . $what . '; only if they agree, call confirm_delete '
                . 'with this confirmation_id. It works once, within ' . PendingDeletes::MINUTES . ' minutes.',
        ]);
    }

    /**
     * Merges the brands, if they're still what the person agreed to. The removed brands' rows are read whole
     * first, and each moved transaction's own brand with them, so undo brings every brand back with its id,
     * moves each transaction back to its own brand, and gives the kept brand back the aliases it had.
     *
     * @param  array{ids?: array<int, int>}  $with
     */
    public function confirm(int $id, string $what, ChangeRecorder $change, array $with = []): array
    {
        $otherIds = array_map('intval', $with['ids'] ?? []);
        $keep = Brand::query()->with('category')->find($id)
            ?? throw ValidationException::withMessages(['confirmation_id' => 'The brand to keep has been deleted since. Nothing was merged.']);
        $others = Brand::query()->with('category')->withCount('transactions')->whereKey($otherIds)->orderBy('id')->get();

        if ($otherIds === [] || $others->count() !== count($otherIds)) {
            throw ValidationException::withMessages(['confirmation_id' => 'A brand to merge has been deleted since. Nothing was merged; call merge_brands again.']);
        }

        if (($now = $this->describeMerge($keep, $others)) !== $what) {
            throw ValidationException::withMessages(['confirmation_id' => "Those brands have changed since: it's now {$now}. "
                . 'Nothing was merged; call merge_brands again, so the person agrees to what would happen now.']);
        }

        // Whole rows, as the database holds them, and each transaction's own brand, before anything moves
        $removed = Brand::query()->whereKey($otherIds)->orderBy('id')->get();
        $keptBefore = Brand::query()->findOrFail($id)->getAttributes();
        $from = Transaction::query()->whereIn('brand_id', $otherIds)->pluck('brand_id', 'id')->map(fn ($brandId) => (int) $brandId)->all();
        $stamps = $this->stamps(Transaction::class, 'brand_id', $otherIds);

        $merged = $this->merge($keep, $otherIds, 'confirmation_id');

        $change->updated($merged['kept'], $keptBefore);
        $change->columnChanged(Transaction::class, 'brand_id', array_combine(
            $merged['moved_transaction_ids'],
            array_map(fn (int $transactionId) => $from[$transactionId]
                ?? throw ValidationException::withMessages(['confirmation_id' => 'A transaction moved while merging. Nothing was merged; try again.']), $merged['moved_transaction_ids']),
        ), $id);
        $this->recordStamps($change, Transaction::class, array_intersect_key($stamps, array_flip($merged['moved_transaction_ids'])));

        // Last, so undo brings the brands back before it moves their transactions back to them
        foreach ($removed as $brand) {
            $change->deleted($brand);
        }

        $moved = self::counted(count($merged['moved_transaction_ids']), 'transaction');

        return [
            'deleted' => $what,
            'summary' => 'Merged ' . ($removed->count() === 1 ? $removed->first()->name : self::counted($removed->count(), 'brand'))
                . " into {$keep->name}" . ($merged['moved_transaction_ids'] === [] ? '' : " ({$moved})"),
        ];
    }

    /**
     * What the merge would do, worked out by BrandService::merge itself and rolled back, so the preview names exactly
     * the aliases it would add and refuses exactly what the service refuses ("Others", too many aliases).
     *
     * @param  Collection<int, Brand>  $others
     * @return array{added_aliases: array<int, string>}
     */
    private function tryMerge(Brand $keep, Collection $others): array
    {
        DB::beginTransaction();

        try {
            return ['added_aliases' => $this->merge($keep, $others->pluck('id')->all(), 'brands')['added_aliases']];
        } finally {
            DB::rollBack();
        }
    }

    // BrandService::merge, its refusals said to the app under $key
    private function merge(Brand $keep, array $otherIds, string $key): array
    {
        try {
            return $this->brands->merge($keep->id, $otherIds);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([$key => $e->getMessage() . ' Nothing was merged.']);
        }
    }

    /**
     * What the person agrees to: "EPPCO SITE 1063 and EPPCO SITE 2000 into Eppco, moving 14 transactions", and, when some come
     * from another category, where their money will count from now on.
     *
     * @param  Collection<int, Brand>  $others
     */
    private function describeMerge(Brand $keep, Collection $others): string
    {
        $what = self::names($others->pluck('name'), 10) . " into {$keep->name}, moving " . self::counted((int) $others->sum('transactions_count'), 'transaction');

        $elsewhere = $others->filter(fn (Brand $brand) => (int) $brand->category_id !== (int) $keep->category_id && $brand->transactions_count > 0);

        if ($elsewhere->isEmpty()) {
            return $what;
        }

        $from = self::names($elsewhere->map(fn (Brand $brand) => $brand->category?->name ?? 'no category')->unique());

        return "{$what}; those from {$from} will count in " . ($keep->category?->name ?? 'no category, like a brand Needs you lists');
    }
}
