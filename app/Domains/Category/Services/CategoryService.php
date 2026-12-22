<?php

namespace App\Domains\Category\Services;

use App\Domains\Account\Models\Account;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\QueryBuilder;
use Spatie\QueryBuilder\AllowedFilter;

class CategoryService
{
    // Money put aside is an account once accounts exist (a transfer into it), so these types take no new categories then
    public const ACCOUNT_TYPES = [Category::SAVINGS, Category::INVESTMENT];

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

    /**
     * A new category. Once an open account exists, never a Savings or Investment one (422 on type): money put aside is
     * a transfer into a savings or investment account then.
     */
    public function create(string $name, string $type, string $color, string $icon): Category
    {
        if (in_array($type, self::ACCOUNT_TYPES, true) && $this->hasOpenAccount()) {
            throw ValidationException::withMessages(['type' => 'Use a savings or investment account instead.']);
        }

        return Category::create([
            'name' => $name,
            'type' => $type,
            'color' => $color,
            'icon' => $icon,
        ]);
    }

    /**
     * Changes only what's given: null leaves a field as it is. Once an open account exists, a category becomes Savings
     * or Investment only if it's that already (422 on type): an existing one keeps working, and can become Income or
     * Expenses.
     */
    public function update(int $id, ?string $name = null, ?string $type = null, ?string $color = null, ?string $icon = null): Category
    {
        $category = Category::findOrFail($id);

        if ($type !== null && $type !== $category->type && in_array($type, self::ACCOUNT_TYPES, true) && $this->hasOpenAccount()) {
            throw ValidationException::withMessages(['type' => 'Savings and investments are accounts now: this category can become income or expenses only.']);
        }

        $category->update(array_filter([
            'name' => $name,
            'type' => $type,
            'color' => $color,
            'icon' => $icon,
        ], fn ($value) => $value !== null));

        return $category;
    }

    // Whether new Savings and Investment categories are off: an open account exists
    public function hasOpenAccount(): bool
    {
        return Account::query()->open()->exists();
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
