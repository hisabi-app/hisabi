<?php

namespace App\Domains\AI\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('breakdown')]
#[Title('Breakdown by category or brand')]
#[Description(
    'Totals for a period per category or per brand, biggest first, with how many transactions each: spending by default, '
    . 'or income, savings or investment. Give a category to see the brands in it.'
)]
#[IsReadOnly]
class Breakdown extends AskTool
{
    private const MAX_ROWS = 50;

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->dateSchema($schema),
            'by' => $schema->string()->enum(['category', 'brand'])->required(),
            ...$this->subjectSchema($schema, brand: false),
            'limit' => $schema->integer()->min(1)->max(self::MAX_ROWS)->description('How many rows, 10 by default.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate(['by' => ['required', 'in:category,brand']], ['by' => 'By is category or brand.']);

        [$from, $to] = $this->range($request);
        $type = $this->type($request);
        $category = $this->category($request);
        $by = $request->string('by')->value();

        $rows = $this->lookup->breakdown($from, $to, $by, $type, $category, $this->limit($request, 10, self::MAX_ROWS));

        return $this->answer([
            ...$this->subject($type, $category, null),
            'by' => $by,
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'rows' => $rows->map(fn (array $row) => [
                'name' => $row['name'] ?? self::NO_BRAND,
                'total' => $row['total'],
                'count' => $row['count'],
            ])->all(),
        ]);
    }
}
