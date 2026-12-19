<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TransactionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'amount' => $this->amount,
            'note' => $this->note,
            'created_at' => $this->created_at?->format('Y-m-d'),
            // when() rather than whenLoaded(), which sends null for a loaded relation that's empty
            'brand' => $this->when($this->relationLoaded('brand'), function () {
                // A transaction whose brand was deleted keeps this shape, so screens (and the wall
                // kiosk's JS until its 4am reload) that read brand.name and brand.category still work
                if (! $this->brand) {
                    return [
                        'id' => null,
                        'name' => 'No brand',
                        'category' => null,
                    ];
                }

                return [
                    'id' => $this->brand->id,
                    'name' => $this->brand->name,
                    'category' => $this->brand->category ? [
                        'id' => $this->brand->category->id,
                        'name' => $this->brand->category->name,
                        'type' => $this->brand->category->type,
                        'color' => $this->brand->category->color,
                        'icon' => $this->brand->category->icon,
                    ] : null,
                ];
            }),
        ];
    }
}

