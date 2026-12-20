<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\LookupService;
use App\Domains\Category\Models\Category;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_categories')]
#[Title('Categories')]
#[Description(
    'Every category, with its id, name, type (expenses, income, savings or investment) and how many brands it has. A brand\'s '
    . 'category decides what its money counts as; budgets count expense categories.'
)]
#[IsReadOnly]
class ListCategories extends AskTool
{
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): ResponseFactory
    {
        // Expenses first, then income, savings and investment, as Hisabi lists the kinds of money
        $order = array_flip(array_values(LookupService::TYPES));

        $categories = Category::query()->withCount('brands')->get()
            ->sortBy(fn (Category $category) => [$order[$category->type] ?? count($order), mb_strtolower($category->name), $category->id])
            ->values();

        return Response::structured([
            'categories' => $categories->map(fn (Category $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'type' => array_search($category->type, LookupService::TYPES, true) ?: null,
                'brands' => (int) $category->brands_count,
            ])->all(),
        ]);
    }
}
