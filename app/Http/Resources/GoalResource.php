<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A goal with its progress; GoalService must have worked it out (getAll(), find()).
 */
class GoalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'amount' => $this->amount,
            'starts_on' => $this->starts_on->toDateString(),
            'due_on' => $this->due_on->toDateString(),
            'progress' => round($this->progress(), 3),
            'start_balance' => round($this->startBalance(), 3),
            'expected' => round($this->expected(), 3),
            'status' => $this->status(),
            'behind_by' => $this->behindBy(),
            'short_by' => $this->shortBy(),
            // The first category's look, for rings and tiles
            'color' => $this->categories->first()?->color,
            'icon' => $this->categories->first()?->icon,
            'categories' => $this->categories->map(fn ($category) => $category->only(['id', 'name', 'type', 'color', 'icon']))->values(),
        ];
    }
}
