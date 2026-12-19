<?php

namespace App\Http\Commands\AI\UndoAiChangeCommand;

use App\Http\Resources\AiChangeResource;
use Illuminate\Http\JsonResponse;
use Spatie\Activitylog\Models\Activity;

readonly class UndoAiChangeCommandResponse
{
    public function __construct(
        private ?Activity $change,
        private ?string $error = null,
        private int $status = 200
    ) {}

    public static function failed(string $error, int $status): self
    {
        return new self(null, $error, $status);
    }

    public function toResponse(): JsonResponse
    {
        return $this->error
            ? response()->json(['message' => $this->error], $this->status)
            : response()->json(['change' => new AiChangeResource($this->change)]);
    }
}
