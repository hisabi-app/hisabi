<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\LookupService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('trend')]
#[Title('Trend over time')]
#[Description(
    'How a total moved over time: the total per day, week (from Monday) or month in a period, quiet ones as 0. '
    . 'Spending by default, or income, savings or investment, optionally for one category or brand. '
    . 'At most ' . LookupService::MAX_POINTS . ' points: use a longer step for a longer period.'
)]
#[IsReadOnly]
class Trend extends AskTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->dateSchema($schema),
            'step' => $schema->string()->enum(LookupService::STEPS)->description('One point per day, week or month, month by default.'),
            ...$this->subjectSchema($schema),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate(['step' => ['nullable', Rule::in(LookupService::STEPS)]], ['step' => 'The step is day, week or month.']);

        [$from, $to] = $this->range($request);
        $type = $this->type($request);
        $category = $this->category($request);
        $brand = $this->brand($request);
        $step = $request->string('step')->value() ?: 'month';

        if ($this->lookup->countPeriods($from, $to, $step) > LookupService::MAX_POINTS) {
            throw ValidationException::withMessages([
                'step' => "That's more than " . LookupService::MAX_POINTS . " points by {$step}: use a longer step or a shorter period.",
            ]);
        }

        $points = $this->lookup->trend($from, $to, $step, $type, $category, $brand);

        return $this->answer([
            ...$this->subject($type, $category, $brand),
            'step' => $step,
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'total' => round(array_sum(array_column($points, 'value')), 2),
            'points' => array_map(fn (array $point) => ['from' => $point['start'], 'to' => $point['end'], 'total' => $point['value']], $points),
        ]);
    }
}
