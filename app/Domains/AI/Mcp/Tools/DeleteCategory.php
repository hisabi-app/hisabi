<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Contracts\ConfirmsDelete;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\PendingDeletes;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandService;
use App\Domains\Budget\Models\Budget;
use App\Domains\Category\Models\Category;
use App\Domains\Category\Services\CategoryService;
use App\Domains\Goal\Models\Goal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('delete_category')]
#[Title('Delete a category: first step')]
#[Description(
    'The first of two steps to delete a category, given by its id (from list_categories) or name. It deletes nothing: it answers with '
    . 'what would go and a confirmation id. Ask the person; only if they agree, call confirm_delete with that id. Its brands stay, with '
    . 'no category: Needs you lists them, and their transactions count in no total until each gets one (categorize_brands). Budgets '
    . 'and goals that count it stop counting it. The id works once, within ' . PendingDeletes::MINUTES . ' minutes.'
)]
// Nothing changes until confirm_delete, which is the step an app should ask about
#[IsReadOnly]
class DeleteCategory extends TidyTool implements ConfirmsDelete
{
    public const KIND = 'category';

    public function __construct(ChangeLog $changes, BrandService $brands, CategoryService $categories, private readonly PendingDeletes $deletes)
    {
        parent::__construct($changes, $brands, $categories);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The category\'s id, from list_categories. Or give category instead.'),
            'category' => $schema->string()->description('The category\'s name, when no id is given.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $category = $this->categoryFrom($request)->loadCount(['brands', 'transactions']);
        $budgets = $this->budgetsCounting($category);

        $what = $this->describeCategory($category, $budgets, $this->goalsCounting($category));
        $pending = $this->deletes->hold(self::KIND, $category->id, $what, $request->user()->getAuthIdentifier(), $this->clientId($request));
        $brands = (int) $category->brands_count;

        return $this->answer(array_filter([
            'would_delete' => $what,
            'category' => [...$this->categoryRow($category), 'brands' => $brands, 'transactions' => (int) $category->transactions_count],
            'leaves' => $brands === 0
                ? 'It has no brands.'
                : ($brands === 1 ? 'Its brand stays' : "Its {$brands} brands stay") . ', with no category: Needs you lists '
                    . ($brands === 1 ? 'it' : 'them') . ', and ' . self::counted((int) $category->transactions_count, 'transaction')
                    . ' count in no total until ' . ($brands === 1 ? 'it gets one' : 'each gets one') . '.',
            'budgets' => $budgets->isEmpty() ? null : $budgets->map(fn (Budget $budget) => [
                'id' => $budget->id,
                'name' => $budget->name,
                // A budget that counted only this category counts nothing once it's gone
                'counts_nothing_after' => $budget->categories_count === 1,
            ])->all(),
            'confirmation_id' => $pending['id'],
            'expires_at' => $pending['expires_at']->toIso8601String(),
            'next' => 'Nothing is deleted yet. Ask the person whether to delete ' . $what . '; only if they agree, call confirm_delete '
                . 'with this confirmation_id. It works once, within ' . PendingDeletes::MINUTES . ' minutes.',
        ], fn ($value) => $value !== null));
    }

    /**
     * Deletes the category, if it's still what the person agreed to delete. Its row is read whole first; CategoryService::delete()
     * leaves its brands with no category and takes its budget_category rows, which it returns whole, so undo brings the category
     * back with its id, puts its brands back in it and its rows back with theirs.
     */
    public function confirm(int $id, string $what, ChangeRecorder $change): array
    {
        $category = Category::query()->withCount(['brands', 'transactions'])->find($id)
            ?? throw ValidationException::withMessages(['confirmation_id' => 'That category has been deleted already.']);

        if (($now = $this->describeCategory($category, $this->budgetsCounting($category), $this->goalsCounting($category))) !== $what) {
            throw ValidationException::withMessages(['confirmation_id' => "That category has changed since: it's now {$now}. "
                . 'Nothing was deleted; call delete_category again, so the person agrees to what would go now.']);
        }

        $row = Category::query()->findOrFail($id);
        $stamps = $this->stamps(Brand::class, 'category_id', [$id]);
        $deleted = $this->categories->delete($id);

        $change->columnChanged(Brand::class, 'category_id', array_fill_keys($deleted['brand_ids'], $id), null);
        $this->recordStamps($change, Brand::class, array_intersect_key($stamps, array_flip($deleted['brand_ids'])));
        $change->rowsDeleted('budget_category', $deleted['budget_category']);
        $change->rowsDeleted('goal_category', $deleted['goal_category']);
        // After the brands, so undo brings the category back before it puts its brands back in it
        $change->deleted($row);

        $count = count($deleted['brand_ids']);

        return [
            'deleted' => $what,
            'summary' => "Deleted the category {$category->name}" . match ($count) {
                0 => '',
                1 => ' (1 brand now has no category)',
                default => " ({$count} brands now have no category)",
            },
        ];
    }

    /**
     * The budgets that count the category, each with how many categories it counts.
     *
     * @return Collection<int, Budget>
     */
    private function budgetsCounting(Category $category): Collection
    {
        return Budget::query()
            ->whereHas('categories', fn ($query) => $query->whereKey($category->id))
            ->withCount('categories')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    private function goalsCounting(Category $category): Collection
    {
        return Goal::query()
            ->whereHas('categories', fn ($query) => $query->whereKey($category->id))
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    // "the category Pets (expenses), with 4 brands and 52 transactions, counted by the Pets and Food budgets and the Vet fund goal":
    // what the person agrees to delete
    private function describeCategory(Category $category, Collection $budgets, Collection $goals): string
    {
        // "Holiday budget" is said as "Holiday", so it isn't "the Holiday budget budget"
        $budgetNames = $budgets->map(fn (Budget $budget) => trim(preg_replace('/\s*budget$/iu', '', $budget->name)) ?: $budget->name);
        $countedBy = array_filter([
            $budgets->isEmpty() ? null : 'the ' . self::names($budgetNames, 10) . ' ' . Str::plural('budget', $budgets->count()),
            $goals->isEmpty() ? null : 'the ' . self::names($goals->pluck('name'), 10) . ' ' . Str::plural('goal', $goals->count()),
        ]);

        return "the category {$category->name} (" . $this->typeWord($category->type) . '), with '
            . self::counted((int) $category->brands_count, 'brand') . ' and ' . self::counted((int) $category->transactions_count, 'transaction')
            . ($countedBy === [] ? '' : ', counted by ' . implode(' and ', $countedBy));
    }
}
