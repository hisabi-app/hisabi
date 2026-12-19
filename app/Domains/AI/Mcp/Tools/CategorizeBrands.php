<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('categorize_brands')]
#[Title('Put brands in a category')]
#[Description(
    'Puts one or more brands in a category, such as the brands without one that Needs you lists (list_brands with uncategorized '
    . 'finds them). Give the category by name, and the brands by id (from list_brands) or by name; a name never makes a new brand. '
    . 'A brand\'s category decides what all of its transactions count as (expenses, income, savings or investment) and which budgets '
    . 'count them. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class CategorizeBrands extends TidyTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'category' => $schema->string()->description('The category to put them in, by name; list_categories gives them.')->required(),
            'ids' => $schema->array()->items($schema->integer())->description('Brand ids, from list_brands.'),
            'brands' => $schema->array()->items($schema->string())->description('Brand names, when no ids are given (or as well).'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate(['category' => ['required', 'string', 'max:255']], [
            'category.required' => 'Give the category to put the brands in, by name; list_categories gives them.',
            'category.string' => 'Give the category to put the brands in, by name; list_categories gives them.',
            'category.max' => 'The category name is too long; 255 characters at most.',
        ]);

        $category = $this->categoryNamed(trim($request->string('category')->value()));
        $brands = $this->brandsFrom($request);

        if ($brands->isEmpty()) {
            throw ValidationException::withMessages(['brands' => 'Give the brands to put in ' . $category->name . ', by id (ids) or name (brands).']);
        }

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($brands, $category) {
            $moved = collect();
            $rows = Brand::query()->whereKey($brands->pluck('id')->all())->get()->keyBy('id');

            foreach ($brands as $brand) {
                $before = $rows[$brand->id]->getAttributes();

                if ((int) $before['category_id'] === (int) $category->id) {
                    continue;
                }

                $change->updated($this->brands->update($brand->id, categoryId: $category->id), $before);
                $moved->push($brand);
            }

            return [
                'moved' => $moved,
                'summary' => $this->summary($moved->pluck('name'), $category),
                'group' => $change->group(),
            ];
        });

        $moved = $result['moved']->pluck('id');

        return $this->answer(array_filter([
            'category' => ['id' => $category->id, 'name' => $category->name, 'type' => $this->typeWord($category->type)],
            'put' => $result['moved']->map(fn (Brand $brand) => ['id' => $brand->id, 'name' => $brand->name])->values()->all(),
            // Already in it: nothing to change
            'already' => $brands->reject(fn (Brand $brand) => $moved->contains($brand->id))
                ->map(fn (Brand $brand) => ['id' => $brand->id, 'name' => $brand->name])->values()->all() ?: null,
            'changed' => $result['group'] !== null,
            'change' => $this->change($result['group'], $result['summary']),
        ], fn ($value) => $value !== null));
    }

    // "Put Corner Shop in Groceries", "Put 5 brands in Groceries"
    private function summary(Collection $names, Category $category): string
    {
        return 'Put ' . ($names->count() === 1 ? $names->first() : self::counted($names->count(), 'brand')) . " in {$category->name}";
    }
}
