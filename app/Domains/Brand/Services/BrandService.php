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

    /**
     * Delete a brand. Its transactions stay, without a brand, until one is picked for them
     * (they show in Needs you). Returns what changed, so a caller can log it or put it back.
     *
     * @return array{brand: Brand, transaction_ids: int[]}
     */
    public function delete(int $id): array
    {
        return DB::transaction(function () use ($id) {
            $brand = Brand::lockForUpdate()->findOrFail($id);

            $transactionIds = Transaction::where('brand_id', $id)->orderBy('id')->pluck('id')->all();
            Transaction::where('brand_id', $id)->update(['brand_id' => null]);

            // Through Eloquent, so the matcher drops the brand from its list
            $brand->delete();

            return [
                'brand' => $brand,
                'transaction_ids' => $transactionIds,
            ];
        });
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

            // "Others" is the per-category catch-all: merging it, or into it, would either delete a
            // catch-all brand transactions still point to, or make "others" an alias that swallows any
            // merchant whose name contains it (e.g. "BROTHERS TRADING")
            foreach ([$keep, ...$others] as $brand) {
                if ($brand->isOthers()) {
                    throw new InvalidArgumentException("\"{$brand->name}\" is a catch-all brand and can't be merged.");
                }
            }

            $keptAliasesBefore = $keep->aliases;

            $movedIds = Transaction::whereIn('brand_id', $otherIds)->orderBy('id')->pluck('id')->all();
            Transaction::whereIn('brand_id', $otherIds)->update(['brand_id' => $keep->id]);

            // Their transactions have moved, so the emptied brands go with one plain query
            Brand::query()->whereKey($otherIds)->toBase()->delete();

            // That delete fires no model events, so drop the matcher's list or it keeps matching the removed brands
            $matcher = app(BrandMatcher::class);
            $matcher->forget();

            $added = [];

            foreach ($others as $other) {
                foreach ([$other->name, ...($other->aliases ?? [])] as $candidate) {
                    $original = trim((string) $candidate);

                    // The brand dialog joins aliases with ", " and splits them back on ",", so a removed
                    // name/alias with a comma ("ACME, INC") would silently become two aliases on the next
                    // save; fold it into a wildcard instead, matching the same merchants as one alias.
                    $alias = preg_replace('/\s*(?:,\s*)+/u', ' * ', $original);
                    $alias = trim(preg_replace('/\s+/u', ' ', $alias));

                    $known = array_map('mb_strtolower', [$keep->name, ...($keep->aliases ?? [])]);

                    // Skip what the kept brand already catches, the aliases added so far included.
                    // The match test uses the original text, since that's what the SMS carry.
                    if (trim($alias, ' *') === ''
                        || in_array(mb_strtolower($alias), $known, true)
                        || $matcher->match($original)?->is($keep)) {
                        continue;
                    }

                    // The brand dialog refuses an alias this long, so merge() must never produce one
                    if (mb_strlen($alias) > Brand::MAX_ALIAS_LENGTH) {
                        throw new InvalidArgumentException(
                            "\"$alias\" is longer than " . Brand::MAX_ALIAS_LENGTH . ' characters and cannot become an alias.'
                        );
                    }

                    $keep->aliases = [...($keep->aliases ?? []), $alias];
                    $keep->save();
                    $added[] = $alias;
                }
            }

            // The brand dialog always sends every alias and refuses to save past this many, so a merge that
            // would cross it would leave the kept brand unable to be edited; stop before that, roll back the
            // moves and deletes above, and let the owner give it a covering wildcard alias first.
            if (count($keep->aliases ?? []) > Brand::MAX_ALIASES) {
                throw new InvalidArgumentException(
                    'Merging would give "' . $keep->name . '" ' . count($keep->aliases) . ' aliases, more than the '
                    . Brand::MAX_ALIASES . ' the brand dialog can save. Give the kept brand a covering wildcard alias first (e.g. "HRBR * PH").'
                );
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
