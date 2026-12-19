<?php

namespace App\Domains\Category\Services;

use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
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
            ->withCount(['transactions', 'brands'])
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

    /**
     * Delete a category. Its brands stay, without a category, until one is picked for them
     * (they show in Needs you), and budgets stop counting it. Returns what changed, so a
     * caller can log it or put it back.
     *
     * @return array{category: Category, brand_ids: int[], budget_ids: int[]}
     */
    public function delete(int $id): array
    {
        return DB::transaction(function () use ($id) {
            $category = Category::lockForUpdate()->findOrFail($id);

            $brandIds = Brand::where('category_id', $id)->orderBy('id')->pluck('id')->all();
            Brand::where('category_id', $id)->update(['category_id' => null]);

            $budgetIds = DB::table('budget_category')->where('category_id', $id)->orderBy('budget_id')->pluck('budget_id')->all();
            DB::table('budget_category')->where('category_id', $id)->delete();

            $category->delete();

            return [
                'category' => $category,
                'brand_ids' => $brandIds,
                'budget_ids' => $budgetIds,
            ];
        });
    }
}
