<?php

namespace App\Domains\Brand\Services;

use App\Domains\Brand\Models\Brand;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Spatie\QueryBuilder\QueryBuilder;
use Spatie\QueryBuilder\AllowedFilter;

class BrandService
{
    public function getPaginated(int $perPage = 50): LengthAwarePaginator
    {
        return QueryBuilder::for(Brand::class)
            ->allowedFilters([
                AllowedFilter::callback('search', function ($query, $value) {
                    $query->where(function($q) use ($value) {
                        $q->where('name', 'LIKE', "%$value%")
                            ->orWhereHas('category', function($builder) use($value) {
                                $builder->where('name', 'LIKE', "%$value%");
                            });
                    });
                }),
                AllowedFilter::exact('category_id'),
            ])
            ->allowedIncludes(['category'])
            ->allowedSorts(['id', 'name'])
            ->defaultSort('-id')
            ->with(['category'])
            ->withCount('transactions')
            ->paginate($perPage);
    }

    public function getAll(): Collection
    {
        return QueryBuilder::for(Brand::class)
            ->allowedFilters([
                AllowedFilter::callback('search', function ($query, $value) {
                    $query->where(function($q) use ($value) {
                        $q->where('name', 'LIKE', "%$value%")
                            ->orWhereHas('category', function($builder) use($value) {
                                $builder->where('name', 'LIKE', "%$value%");
                            });
                    });
                }),
                AllowedFilter::exact('category_id'),
            ])
            ->allowedIncludes(['category'])
            ->allowedSorts(['id', 'name'])
            ->defaultSort('-id')
            ->with(['category'])
            ->get();
    }

    public function create(string $name, ?int $categoryId = null, ?array $aliases = null): Brand
    {
        return Brand::create([
            'name' => $name,
            'category_id' => $categoryId,
            'aliases' => $aliases ?: null,
        ]);
    }

    /**
     * Changes only what's given: null leaves a field as it is, and empty aliases clear them.
     */
    public function update(int $id, ?string $name = null, ?int $categoryId = null, ?array $aliases = null): Brand
    {
        $brand = Brand::findOrFail($id);

        $changes = array_filter([
            'name' => $name,
            'category_id' => $categoryId,
        ], fn ($value) => $value !== null);

        if ($aliases !== null) {
            $changes['aliases'] = $aliases ?: null;
        }

        $brand->update($changes);

        return $brand;
    }

    public function delete(int $id): Brand
    {
        $brand = Brand::findOrFail($id);
        $brand->delete();
        return $brand;
    }

    /**
     * Fold other brands into one: their transactions move to the kept brand, their names
     * and aliases become its aliases (so their SMS keep landing on it), and they're removed.
     * Returns what changed, so a caller can log it or put it back.
     *
     * @param int[] $otherIds
     * @return array{
     *     kept: Brand,
     *     kept_aliases_before: ?array,
     *     added_aliases: string[],
     *     removed: array<int, array{id: int, name: string, aliases: ?array, category_id: ?int, created_at: ?string}>,
     *     moved_transaction_ids: int[],
     * }
     */
    public function merge(int $keepId, array $otherIds): array
    {
        $otherIds = array_values(array_unique(array_map('intval', $otherIds)));

        if ($otherIds === []) {
            throw new InvalidArgumentException('Pick at least one brand to merge.');
        }

        if (in_array($keepId, $otherIds, true)) {
            throw new InvalidArgumentException("A brand can't be merged into itself.");
        }

        return DB::transaction(function () use ($keepId, $otherIds) {
            $keep = Brand::lockForUpdate()->findOrFail($keepId);
            $others = Brand::lockForUpdate()->findOrFail($otherIds);
            $keptAliasesBefore = $keep->aliases;

            $movedIds = Transaction::whereIn('brand_id', $otherIds)->orderBy('id')->pluck('id')->all();
            Transaction::whereIn('brand_id', $otherIds)->update(['brand_id' => $keep->id]);

            // A plain query, not $brand->delete(), so Brand::booted()'s cascade to transactions never runs
            Brand::query()->whereKey($otherIds)->toBase()->delete();

            // That delete fires no model events, so drop the matcher's list or it keeps matching the removed brands
            $matcher = app(BrandMatcher::class);
            $matcher->forget();

            $added = [];

            foreach ($others as $other) {
                foreach ([$other->name, ...($other->aliases ?? [])] as $candidate) {
                    $candidate = trim((string) $candidate);
                    $known = array_map('mb_strtolower', [$keep->name, ...($keep->aliases ?? [])]);

                    // Skip what the kept brand already catches, the aliases added so far included
                    if (trim($candidate, ' *') === ''
                        || in_array(mb_strtolower($candidate), $known, true)
                        || $matcher->match($candidate)?->is($keep)) {
                        continue;
                    }

                    $keep->aliases = [...($keep->aliases ?? []), $candidate];
                    $keep->save();
                    $added[] = $candidate;
                }
            }

            return [
                'kept' => $keep->fresh(),
                'kept_aliases_before' => $keptAliasesBefore,
                'added_aliases' => $added,
                'removed' => $others->map(fn (Brand $other) => [
                    'id' => $other->id,
                    'name' => $other->name,
                    'aliases' => $other->aliases,
                    'category_id' => $other->category_id,
                    'created_at' => $other->created_at?->toDateTimeString(),
                ])->values()->all(),
                'moved_transaction_ids' => $movedIds,
            ];
        });
    }
}
