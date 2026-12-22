<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\LookupService;
use App\Domains\Category\Models\Category;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('balance')]
#[Title('Balance now')]
#[Description(
    'What there is in total right now, all time rather than for a period: net worth, cash, savings, investments, or everything one category or brand adds up to. '
    . 'Once the owner has an account that counts toward net worth, the four come from the accounts (net worth: what they hold less what is owed on cards and loans; cash: current and cash accounts; savings: savings accounts; investments: investment accounts), '
    . 'and until then from the categories (net worth: income less spending; cash: also less savings and investment; savings and investments: what went to those categories); `from` in the result says which. '
    . 'With the change since the month started, and the balance at the end of each of the last 12 months (this month\'s is today\'s).'
)]
#[IsReadOnly]
class Balance extends AskTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(array_keys(LookupService::BALANCES))
                ->description('Which balance, net_worth by default. Ignored when a category or brand is given.'),
            'category' => $schema->string()->description('A category name.'),
            'brand' => $schema->string()->description('A brand (merchant) name.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $kinds = array_keys(LookupService::BALANCES);
        $request->validate(['kind' => ['nullable', Rule::in($kinds)]], ['kind' => 'The kind is one of ' . implode(', ', $kinds) . '.']);

        $kind = $request->string('kind')->value() ?: 'net_worth';
        $category = $this->category($request);
        $brand = $this->brand($request);
        $balance = $this->lookup->balance($kind, $category, $brand);

        // How it moved this month means something for money kept, not for spending that only ever adds up
        $type = $brand?->category?->type ?? $category?->type;
        $kept = ($brand ?? $category) === null || in_array($type, [Category::SAVINGS, Category::INVESTMENT], true);
        $comparison = $kept ? $this->lookup->comparison($balance['total'], $balance['month_start'], 'than at the start of ' . now()->format('F')) : null;

        // The points run month by month up to this one
        $months = count($balance['points']);
        $monthEnds = array_map(fn (array $point, int $i) => [
            'month' => now()->startOfMonth()->subMonthsNoOverflow($months - 1 - $i)->format('Y-m'),
            'balance' => $point['value'],
        ], $balance['points'], array_keys($balance['points']));

        return $this->answer([
            // With no category or brand, `from` says whether this came from the accounts or the category formulas
            ...(($brand ?? $category) ? $this->subject(null, $category, $brand) : ['kind' => $kind, 'from' => $balance['from']]),
            'balance' => $balance['total'],
            'change_this_month' => $this->lookup->describe($comparison),
            'month_ends' => $monthEnds,
        ]);
    }
}
