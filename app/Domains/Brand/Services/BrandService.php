<?php

namespace App\Domains\Brand\Services;

use App\Domains\Brand\Models\Brand;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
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
}
