<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BrandResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'aliases' => $this->aliases ?? [],
            'category' => $this->whenLoaded('category', function () {
                return [
                    'id' => $this->category->id,
                    'name' => $this->category->name,
                    // So a brand picker can put the kind of money asked for first, without reading the categories
                    'type' => $this->category->type,
                    'color' => $this->category->color,
                    'icon' => $this->category->icon,
                ];
            }),
            'transactionsCount' => $this->transactions_count ?? 0,
        ];
    }
}
