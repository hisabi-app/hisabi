<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BalanceCheckResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // The stored wall-clock moment, never converted: its first 10 characters are the day
            'at' => $this->at->toIso8601String(),
            // As the bank shows it: held, or owed for a debt
            'balance' => $this->balance,
            'source' => $this->source,
        ];
    }
}
