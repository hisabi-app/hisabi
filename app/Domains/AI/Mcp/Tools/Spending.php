<?php

namespace App\Domains\AI\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('spending')]
#[Title('Spending in a period')]
#[Description(
    'The total for a period: spending by default, or income, savings or investment, optionally for one category or brand. '
    . 'Compared with the period before: this month so far with the same point last month, whole months with as many months before, '
    . 'other periods with as many days just before.'
)]
#[IsReadOnly]
class Spending extends AskTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->dateSchema($schema),
            ...$this->subjectSchema($schema),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        [$from, $to] = $this->range($request);
        $type = $this->type($request);
        $category = $this->category($request);
        $brand = $this->brand($request);

        $result = $this->lookup->total($from, $to, $type, $category, $brand);

        return $this->answer([
            ...$this->subject($type, $category, $brand),
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'total' => $result['total'],
            'previous' => $result['previous'],
            'comparison' => $this->lookup->describe($result['comparison']),
        ]);
    }
}
