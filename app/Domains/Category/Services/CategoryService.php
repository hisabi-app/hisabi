<?php

namespace App\Domains\Category\Services;

use App\Domains\Category\Models\Category;
use Illuminate\Database\Eloquent\Collection;
use Spatie\QueryBuilder\QueryBuilder;
use Spatie\QueryBuilder\AllowedFilter;

class CategoryService
{
    public function getAll(): Collection
    {
        return QueryBuilder::for(Category::class)
            ->allowedFilters([
                AllowedFilter::callback('search', function ($query, $value) {
                    $query->where('name', 'LIKE', "%$value%");
                }),
                AllowedFilter::exact('type'),
            ])
            ->allowedSorts(['id', 'name', 'type'])
            ->defaultSort('-id')
            ->withCount('transactions')
            ->get();
    }

    public function create(string $name, string $type, string $color, string $icon): Category
    {
        return Category::create([
            'name' => $name,
            'type' => $type,
            'color' => $color,
            'icon' => $icon,
        ]);
    }

    /**
     * Changes only what's given: null leaves a field as it is.
     */
    public function update(int $id, ?string $name = null, ?string $type = null, ?string $color = null, ?string $icon = null): Category
    {
        $category = Category::findOrFail($id);

        $category->update(array_filter([
            'name' => $name,
            'type' => $type,
            'color' => $color,
            'icon' => $icon,
        ], fn ($value) => $value !== null));

        return $category;
    }

    public function delete(int $id): Category
    {
        $category = Category::findOrFail($id);
        $category->delete();
        return $category;
    }
}
