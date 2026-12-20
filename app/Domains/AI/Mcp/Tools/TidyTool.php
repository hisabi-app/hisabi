<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Brand\Services\BrandService;
use App\Domains\Category\Models\Category;
use App\Domains\Category\Services\CategoryService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/**
 * What the Tidy tools (categorize_brands, update_brand, merge_brands, delete_brand and the category tools) share:
 * brands and categories given by id or named in plain words (never made new), the brand-name rules AGENT.md sets
 * out, and a brand or category said in a few words. Writes go through BrandService and CategoryService, as the
 * app's own do.
 */
abstract class TidyTool extends WriteTool
{
    // How many brands one call may name
    public const MAX_BRANDS = 100;

    // The colors and icons the app's category dialog offers (components/ui/icon-color-selector.tsx, Utils/categoryIcons.tsx)
    public const COLORS = ['red', 'blue', 'green', 'orange', 'purple', 'pink', 'indigo', 'gray'];

    public const ICONS = [
        'wallet', 'credit-card', 'bank', 'coins', 'currency-dollar', 'trend-up', 'chart-line',
        'shopping-cart', 'storefront', 'gift',
        'house', 'buildings', 'building-office',
        'car', 'bus', 'taxi', 'train', 'bicycle', 'airplane-tilt', 'boat',
        'utensils', 'pizza', 'hamburger', 'fork-knife', 'coffee', 'wine', 'beer-bottle', 'ice-cream',
        'first-aid', 'heartbeat', 'hospital', 'pill', 'heart', 'barbell',
        'graduation-cap', 'book-open', 'books', 'backpack',
        'game-controller', 'film-slate', 'television', 'music-note', 'headphones',
        't-shirt', 'scissors', 'palette',
        'device-mobile', 'desktop', 'laptop', 'phone', 'camera',
        'lightning', 'wrench', 'hammer',
        'dog', 'cat', 'paw-print',
        'baby', 'baby-carriage',
        'tree', 'plant', 'flower',
        'envelope-simple', 'newspaper',
        'briefcase',
        'globe', 'map-pin',
    ];

    public function __construct(
        ChangeLog $changes,
        protected readonly BrandService $brands,
        protected readonly CategoryService $categories,
    ) {
        parent::__construct($changes);
    }

    /**
     * The brand given by id, or else named in plain words, under $idKey and $nameKey.
     */
    protected function brandFrom(Request $request, string $idKey = 'id', string $nameKey = 'brand'): Brand
    {
        $request->validate([
            $idKey => ['nullable', 'integer', 'min:1'],
            $nameKey => ['nullable', 'string', 'max:255'],
        ], [
            "{$idKey}.integer" => 'The id is a whole number, from list_brands.',
            "{$idKey}.min" => 'The id is a whole number, from list_brands.',
            "{$nameKey}.string" => 'Give the brand\'s name, or its id from list_brands.',
            "{$nameKey}.max" => 'The brand name is too long; 255 characters at most.',
        ]);

        if (filled($request->get($idKey))) {
            return $this->brandWithId((int) $request->get($idKey), $idKey);
        }

        $name = trim((string) $request->get($nameKey));

        if ($name === '') {
            throw ValidationException::withMessages([$nameKey => 'Give the brand\'s name, or its id from list_brands.']);
        }

        return $this->existingBrand($name, $nameKey);
    }

    /**
     * Brands given as a list of ids and a list of names (either or both), each once, in the order given.
     *
     * @return Collection<int, Brand>
     */
    protected function brandsFrom(Request $request, string $idsKey = 'ids', string $namesKey = 'brands'): Collection
    {
        $max = self::MAX_BRANDS;
        $request->validate([
            $idsKey => ['nullable', 'array', 'list', "max:{$max}"],
            "{$idsKey}.*" => ['integer', 'min:1'],
            $namesKey => ['nullable', 'array', 'list', "max:{$max}"],
            "{$namesKey}.*" => ['required', 'string', 'max:255'],
        ], [
            "{$idsKey}.array" => 'Give the ids as a list, like [12, 15]; list_brands gives them.',
            "{$idsKey}.list" => 'Give the ids as a list, like [12, 15]; list_brands gives them.',
            "{$idsKey}.max" => "At most {$max} brands at once.",
            "{$idsKey}.*.integer" => 'Each id is a whole number, from list_brands.',
            "{$idsKey}.*.min" => 'Each id is a whole number, from list_brands.',
            "{$namesKey}.array" => 'Give the brands as a list of names, like ["Corner Shop"].',
            "{$namesKey}.list" => 'Give the brands as a list of names, like ["Corner Shop"].',
            "{$namesKey}.max" => "At most {$max} brands at once.",
            "{$namesKey}.*.required" => 'A brand name is empty.',
            "{$namesKey}.*.string" => 'Each brand is a name, like "Corner Shop".',
            "{$namesKey}.*.max" => 'A brand name is too long; 255 characters at most.',
        ]);

        // The ids in one query, and every brand's name once for all the names
        $ids = collect($request->get($idsKey) ?? [])->map(fn ($id) => (int) $id);
        $found = $ids->isEmpty() ? collect() : Brand::query()->with('category')->whereKey($ids->unique()->all())->get()->keyBy('id');

        if (($missing = $ids->first(fn (int $id) => ! $found->has($id))) !== null) {
            throw ValidationException::withMessages([$idsKey => "No brand has id {$missing}. list_brands gives the ids."]);
        }

        $names = collect($request->get($namesKey) ?? []);
        $all = $names->isEmpty() ? null : Brand::query()->orderBy('id')->get(['id', 'name']);

        $brands = $ids->map(fn (int $id) => $found[$id])
            ->concat($names->map(fn ($name) => $this->existingBrand(trim((string) $name), $namesKey, $all)))
            ->unique('id')
            ->values();

        if ($brands->count() > $max) {
            throw ValidationException::withMessages([$idsKey => "At most {$max} brands at once."]);
        }

        return $brands;
    }

    protected function brandWithId(int $id, string $key = 'id'): Brand
    {
        return Brand::query()->with('category')->find($id)
            ?? throw ValidationException::withMessages([$key => "No brand has id {$id}. list_brands gives the ids."]);
    }

    /**
     * The existing brand named in plain words, never a new one: a brand with exactly that name, or else the one
     * the name matches the way an SMS merchant does (a brand whose name or alias appears in it). Refused with the
     * ids when several brands share the name, and with the closest names when none matches. $all is every brand's
     * id and name, when the caller has read them already.
     */
    protected function existingBrand(string $name, string $key = 'brand', ?Collection $all = null): Brand
    {
        $needle = Str::lower(trim($name));
        $all ??= Brand::query()->orderBy('id')->get(['id', 'name']);
        $named = fn (string $lower) => $all->filter(fn (Brand $brand) => Str::lower(trim($brand->name)) === $lower);

        $brand = $named($needle)->first() ?? app(BrandMatcher::class)->match($name);

        if (! $brand) {
            [$closest, $names] = app(LookupService::class)->findBrand($name);

            $this->notFound('brand', $name, $closest ? [$closest->name] : $names, $key);
        }

        $same = $named(Str::lower(trim($brand->name)));

        if ($same->count() > 1) {
            throw ValidationException::withMessages([
                $key => "{$same->count()} brands are named {$brand->name} (ids " . $same->pluck('id')->join(', ', ' and ') . '); give the id. list_brands gives them.',
            ]);
        }

        return Brand::query()->with('category')->findOrFail($brand->id);
    }

    /**
     * The category given by id, or else named in plain words (refused with the closest names when it isn't clear).
     */
    protected function categoryFrom(Request $request): Category
    {
        $request->validate([
            'id' => ['nullable', 'integer', 'min:1'],
            'category' => ['nullable', 'string', 'max:255'],
        ], [
            'id.integer' => 'The id is a whole number, from list_categories.',
            'id.min' => 'The id is a whole number, from list_categories.',
            'category.string' => 'Give the category\'s name, or its id from list_categories.',
            'category.max' => 'The category name is too long; 255 characters at most.',
        ]);

        if (filled($request->get('id'))) {
            $id = (int) $request->get('id');

            return Category::query()->find($id)
                ?? throw ValidationException::withMessages(['id' => "No category has id {$id}. list_categories gives the ids."]);
        }

        $name = trim((string) $request->get('category'));

        if ($name === '') {
            throw ValidationException::withMessages(['category' => 'Give the category\'s name, or its id from list_categories.']);
        }

        return $this->categoryNamed($name);
    }

    /**
     * The category dialog's fields (CreateCategoryRequest, UpdateCategoryRequest), in the tools' words.
     *
     * @return array<string, array<int, mixed>>
     */
    protected static function categoryRules(bool $required): array
    {
        $needed = $required ? 'required' : 'nullable';

        return [
            'name' => [$needed, 'string', 'max:255'],
            'type' => [$needed, 'string', Rule::in(array_keys(LookupService::TYPES))],
            'color' => ['nullable', 'string', Rule::in(self::COLORS)],
            'icon' => ['nullable', 'string', Rule::in(self::ICONS)],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected static function categoryMessages(): array
    {
        $types = 'The type is expenses, income, savings or investment.';

        return [
            'name.required' => 'Give the category a name, like "Pets".',
            'name.string' => 'The name is text, like "Pets".',
            'name.max' => 'The name is too long; 255 characters at most.',
            'type.required' => $types,
            'type.string' => $types,
            'type.in' => $types,
            'color.string' => 'The color is one of ' . implode(', ', self::COLORS) . '.',
            'color.in' => 'The color is one of ' . implode(', ', self::COLORS) . '.',
            'icon.string' => 'The icon is one of the category dialog\'s, like shopping-cart, car or paw-print.',
            'icon.in' => 'The icon is one of the category dialog\'s, like shopping-cart, car or paw-print.',
        ];
    }

    /**
     * Each row's updated_at as the database holds it, by id, read before a service moves rows with a query-builder
     * UPDATE through Eloquent (BrandService moving transactions, CategoryService leaving brands without a category),
     * which stamps updated_at on every row it moves.
     *
     * @param  class-string<Model>  $model
     * @return array<int, mixed>
     */
    protected function stamps(string $model, string $column, array $values): array
    {
        $instance = new $model;

        return DB::table($instance->getTable())->whereIn($column, $values)->pluck($instance->getUpdatedAtColumn(), $instance->getKeyName())->all();
    }

    /**
     * Records the updated_at that UPDATE stamped on the rows in $before (from stamps(), limited to the rows it moved),
     * as a column change, so undo gives each row its own back and the database is exactly as it was.
     *
     * @param  class-string<Model>  $model
     * @param  array<int, mixed>  $before
     */
    protected function recordStamps(ChangeRecorder $change, string $model, array $before): void
    {
        if ($before === []) {
            return;
        }

        $instance = new $model;
        $column = $instance->getUpdatedAtColumn();

        // One UPDATE stamped them all alike
        $change->columnChanged($model, $column, $before, DB::table($instance->getTable())->where($instance->getKeyName(), array_key_first($before))->value($column));
    }

    // Refused when another category already has this name, any case
    protected function refuseTakenCategoryName(string $name, ?Category $except = null, string $key = 'name'): void
    {
        $taken = Category::query()->get(['id', 'name'])
            ->first(fn (Category $category) => $category->id !== $except?->id && Str::lower(trim($category->name)) === Str::lower($name));

        if ($taken) {
            throw ValidationException::withMessages([$key => "There's already a category named {$taken->name} (id {$taken->id})."]);
        }
    }

    // A category's per-category catch-all brand is never merged away, deleted or renamed
    protected function refuseOthers(Brand $brand, string $doing, string $key): void
    {
        if ($brand->isOthers()) {
            $of = $brand->category ? "the catch-all brand of {$brand->category->name}" : 'a catch-all brand';

            throw ValidationException::withMessages([
                $key => "{$brand->name} (id {$brand->id}) is {$of}, which holds its odd merchants; it can't be {$doing}.",
            ]);
        }
    }

    /**
     * A brand as the Tidy tools answer with it. Load category first, and count transactions for a list.
     *
     * @return array<string, mixed>
     */
    protected function brandRow(Brand $brand): array
    {
        return array_filter([
            'id' => $brand->id,
            'name' => $brand->name,
            'aliases' => array_values($brand->aliases ?? []),
            'category' => $brand->category ? ['id' => $brand->category->id, 'name' => $brand->category->name] : null,
            'transactions' => isset($brand->transactions_count) ? (int) $brand->transactions_count : null,
        ], fn ($value, $key) => $key !== 'transactions' || $value !== null, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * A category as the category tools answer with it.
     *
     * @return array<string, mixed>
     */
    protected function categoryRow(Category $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'type' => $this->typeWord($category->type),
            'color' => $category->color,
            'icon' => $category->icon,
        ];
    }

    // "expenses", "income", "savings" or "investment", the words the tools use for a category's type
    protected function typeWord(?string $type): string
    {
        return array_search($type, LookupService::TYPES, true) ?: 'other';
    }

    // "1 transaction", "12 transactions"
    protected static function counted(int $count, string $noun): string
    {
        return $count . ' ' . Str::plural($noun, $count);
    }

    // "Corner Shop", "Corner Shop and Green Bakery", "Corner Shop, Green Bakery and 3 more"
    protected static function names(Collection $names, int $show = 5): string
    {
        $names = $names->values();

        return $names->count() > $show
            ? $names->take($show - 1)->join(', ') . ' and ' . ($names->count() - $show + 1) . ' more'
            : $names->join(', ', ' and ');
    }
}
