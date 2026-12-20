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
     * (they show in Needs you), and budgets and goals stop counting it. Returns what changed, so a
     * caller can log it or put it back.
     *
     * @return array{category: Category, brand_ids: int[], budget_ids: int[], budget_category: array[], goal_ids: int[], goal_category: array[]}
     */
    public function delete(int $id): array
    {
        return DB::transaction(function () use ($id) {
            $category = Category::lockForUpdate()->findOrFail($id);

            $brandIds = Brand::where('category_id', $id)->orderBy('id')->pluck('id')->all();
            Brand::where('category_id', $id)->update(['category_id' => null]);

            // Read the pivot rows whole (not just budget_id) so an undo can re-insert them exactly as they were.
            $budgetCategoryRows = DB::table('budget_category')->where('category_id', $id)->orderBy('budget_id')->get();
            $budgetIds = $budgetCategoryRows->pluck('budget_id')->all();
            DB::table('budget_category')->where('category_id', $id)->delete();

            $goalCategoryRows = DB::table('goal_category')->where('category_id', $id)->orderBy('goal_id')->get();
            DB::table('goal_category')->where('category_id', $id)->delete();

            $category->delete();

            return [
                'category' => $category,
                'brand_ids' => $brandIds,
                'budget_ids' => $budgetIds,
                'budget_category' => $budgetCategoryRows->map(fn ($row) => [
                    'id' => $row->id,
                    'budget_id' => $row->budget_id,
                    'category_id' => $row->category_id,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ])->all(),
                'goal_ids' => $goalCategoryRows->pluck('goal_id')->all(),
                'goal_category' => $goalCategoryRows->map(fn ($row) => [
                    'id' => $row->id,
                    'goal_id' => $row->goal_id,
                    'category_id' => $row->category_id,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ])->all(),
            ];
        });
    }
}
