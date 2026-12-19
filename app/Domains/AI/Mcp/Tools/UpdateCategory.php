<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\LookupService;
use App\Domains\Category\Models\Category;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('update_category')]
#[Title('Change a category')]
#[Description(
    'Renames a category, or changes its type, color or icon, as the app\'s category dialog does; give the category by id (from '
    . 'list_categories) or name, and only what changes. A new name must not be another category\'s. Changing the type moves all of its '
    . 'money between totals: from expenses to income, savings or investment, its transactions stop counting as spending (and in the '
    . 'budgets that count it), and the other way they start; tell the person before changing it. The change is logged and can be '
    . 'undone with undo_change.'
)]
#[IsDestructive(false)]
class UpdateCategory extends TidyTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The category\'s id, from list_categories. Or give category instead.'),
            'category' => $schema->string()->description('The category\'s name, when no id is given.'),
            'name' => $schema->string()->description('A new name for it.'),
            'type' => $schema->string()->enum(array_keys(LookupService::TYPES))->description('A new type: what its brands\' money counts as.'),
            'color' => $schema->string()->enum(self::COLORS)->description('A new color.'),
            'icon' => $schema->string()->enum(self::ICONS)->description('A new icon.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate(self::categoryRules(required: false), self::categoryMessages());

        $category = $this->categoryFrom($request);
        $name = filled($request->get('name')) ? trim($request->string('name')->value()) : null;
        $type = filled($request->get('type')) ? LookupService::TYPES[$request->string('type')->value()] : null;
        $color = $request->get('color') ?: null;
        $icon = $request->get('icon') ?: null;

        if ($name === null && $type === null && $color === null && $icon === null) {
            throw ValidationException::withMessages(['name' => 'Give at least one of name, type, color or icon to change.']);
        }

        $changes = array_filter([
            'name' => $name,
            'type' => $type,
            'color' => $color,
            'icon' => $icon,
        ], fn ($value, $field) => $value !== null && $value !== $category->{$field}, ARRAY_FILTER_USE_BOTH);

        if (isset($changes['name'])) {
            $this->refuseTakenCategoryName($changes['name'], $category);
        }

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($category, $changes) {
            if ($changes === []) {
                return ['category' => $category, 'summary' => '', 'group' => null];
            }

            $before = Category::query()->findOrFail($category->id)->getAttributes();
            $updated = $this->categories->update($category->id, ...$changes);
            $change->updated($updated, $before);

            return ['category' => $updated, 'summary' => $this->summary($category, $changes), 'group' => $change->group()];
        });

        return $this->answer(array_filter([
            'category' => $this->categoryRow($result['category']),
            'changed' => $result['group'] !== null,
            'note' => isset($changes['type']) ? $this->typeNote($category, $changes['type']) : null,
            'change' => $this->change($result['group'], $result['summary']),
        ], fn ($value) => $value !== null));
    }

    /**
     * "Renamed Food to Groceries", "Changed Groceries from expenses to savings", "Changed the color of Groceries to green",
     * joined with semicolons when a call changed several of these.
     *
     * @param  array<string, string>  $changes
     */
    private function summary(Category $before, array $changes): string
    {
        $name = $changes['name'] ?? $before->name;

        return collect([
            isset($changes['name']) ? "Renamed {$before->name} to {$name}" : null,
            isset($changes['type']) ? "Changed {$name} from " . $this->typeWord($before->type) . ' to ' . $this->typeWord($changes['type']) : null,
            isset($changes['color']) ? "Changed the color of {$name} to {$changes['color']}" : null,
            isset($changes['icon']) ? "Changed the icon of {$name} to {$changes['icon']}" : null,
        ])->filter()->join('; ');
    }

    // Where the category's money counts now, said whenever its type changed
    private function typeNote(Category $category, string $type): string
    {
        $count = $category->transactions()->count();

        return ($count === 1 ? 'Its 1 transaction now counts' : "Its {$count} transactions now count") . ' as ' . $this->typeWord($type)
            . ', no longer as ' . $this->typeWord($category->type) . '.';
    }
}
