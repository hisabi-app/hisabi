<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\LookupService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('create_category')]
#[Title('Create a category')]
#[Description(
    'Creates a category, as the app\'s category dialog does: a name no other category has, its type (expenses, income, savings or '
    . 'investment: what the money of its brands counts as; only expenses count as spending), and a color and icon from the dialog\'s '
    . '(gray and wallet when not given). It starts with no brands: categorize_brands puts brands in it. Once the owner has an open '
    . 'account, a new category is expenses or income only: money put aside goes to a savings or investment account then (a transfer '
    . 'into it; move_brand_to_account moves a savings or investment brand\'s history there). The change is logged and can be undone '
    . 'with undo_change.'
)]
#[IsDestructive(false)]
class CreateCategory extends TidyTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('The category\'s name, like "Pets".')->required(),
            'type' => $schema->string()->enum(array_keys(LookupService::TYPES))->description('What its brands\' money counts as.')->required(),
            'color' => $schema->string()->enum(self::COLORS)->description('Its color, gray by default.'),
            'icon' => $schema->string()->enum(self::ICONS)->description('Its icon, wallet by default.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate(self::categoryRules(required: true), self::categoryMessages());

        $name = trim($request->string('name')->value());

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Give the category a name, like "Pets".']);
        }

        $this->refuseTakenCategoryName($name);

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($request, $name) {
            $category = $this->categories->create(
                $name,
                LookupService::TYPES[$request->string('type')->value()],
                $request->get('color') ?: 'gray',
                $request->get('icon') ?: 'wallet',
            );
            $change->created($category);

            return ['category' => $category, 'summary' => "Created the category {$category->name}", 'group' => $change->group()];
        });

        return $this->answer([
            'category' => $this->categoryRow($result['category']),
            'change' => $this->change($result['group'], $result['summary']),
        ]);
    }
}
