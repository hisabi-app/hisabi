<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\Activitylog\Models\Activity;

/**
 * One change an AI app made, as ChangeLog keeps it (its summary activity)
 *
 * @mixin Activity
 */
class AiChangeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'group' => $this->getProperty('group'),
            'summary' => $this->description,
            'app' => $this->getProperty('app'),
            'created_at' => $this->created_at->toIso8601String(),
            'undone_at' => $this->getProperty('undone_at'),
        ];
    }
}
