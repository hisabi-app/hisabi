<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Brand\Models\Brand;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_brands')]
#[Title('Brands')]
#[Description(
    'Brands (merchants), most used first: each with its id, name, aliases (other text that matches it in SMS; * stands for any text), '
    . 'category (or null) and how many transactions it has. Filter by text in the name or an alias, by category, or to brands '
    . 'without a category (uncategorized): those are what Hisabi\'s Needs you lists for the owner to sort, and their transactions '
    . 'count in no total until they have one.'
)]
#[IsReadOnly]
class ListBrands extends AskTool
{
    public const MAX_ROWS = 200;

    public function schema(JsonSchema $schema): array
    {
        return [
            'text' => $schema->string()->description('Words in the brand\'s name or one of its aliases, any case.'),
            'category' => $schema->string()->description('A category name: only its brands.'),
            'uncategorized' => $schema->boolean()->description('Only brands without a category, the ones Needs you lists.'),
            'limit' => $schema->integer()->min(1)->max(self::MAX_ROWS)->description('How many to list, 50 by default.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate([
            'text' => ['nullable', 'string', 'max:255'],
            'uncategorized' => ['nullable', 'boolean'],
        ], [
            'text.string' => 'The text is words to look for, like "corner".',
            'text.max' => 'The text is too long; 255 characters at most.',
            'uncategorized.boolean' => 'uncategorized is true or false.',
        ]);

        $limit = $this->limit($request, 50, self::MAX_ROWS);
        $text = trim((string) $request->get('text'));
        $category = $this->category($request);
        $uncategorized = $request->boolean('uncategorized');

        if ($category && $uncategorized) {
            throw ValidationException::withMessages(['uncategorized' => 'Give a category or uncategorized, not both.']);
        }

        $query = Brand::query()
            ->when($text !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('name', 'like', "%{$text}%")
                // aliases is a JSON list; its text is searched as a whole, any case
                ->orWhereRaw('LOWER(aliases) LIKE ?', ['%' . Str::lower($text) . '%'])))
            ->when($category, fn (Builder $query) => $query->where('category_id', $category->id))
            ->when($uncategorized, fn (Builder $query) => $query->whereNull('category_id'));

        $total = (clone $query)->count();

        $brands = $query->with('category:id,name')
            ->withCount('transactions')
            ->orderByDesc('transactions_count')
            ->orderBy('name')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        return Response::structured([
            'brands' => $brands->map(fn (Brand $brand) => [
                'id' => $brand->id,
                'name' => $brand->name,
                'aliases' => array_values($brand->aliases ?? []),
                'category' => $brand->category ? ['id' => $brand->category->id, 'name' => $brand->category->name] : null,
                'transactions' => (int) $brand->transactions_count,
            ])->all(),
            // How many brands match, more than are listed when it's past the limit
            'total' => $total,
        ]);
    }
}
