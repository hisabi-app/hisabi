<?php

namespace App\Http\Resources;

use App\Domains\Transaction\Models\Transaction;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

class TransactionResource extends JsonResource
{
    /**
     * Transactions as the lists send them, their brands, accounts and transfers loaded at once.
     *
     * @param  iterable<int, Transaction>  $transactions
     */
    public static function loaded(iterable $transactions): AnonymousResourceCollection
    {
        $transactions = new EloquentCollection(collect($transactions)->values()->all());
        $transactions->loadMissing(['brand.category', 'account']);
        Transaction::loadTransfers($transactions);

        return static::collection($transactions);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // In its account's currency (the main one on no account)
            'amount' => $this->amount,
            // The same in the main currency, which totals add up; null while its account's currency has no rate at all
            'base_amount' => $this->base_amount,
            'note' => $this->note,
            'created_at' => $this->created_at?->format('Y-m-d'),
            // Which way the money moved on its account: out or in
            'direction' => $this->direction,
            // Sent when loaded, like brand; null for a transaction on no account. The amount is in its currency
            'account' => $this->when($this->relationLoaded('account'), fn () => $this->account ? [
                'id' => $this->account->id,
                'name' => $this->account->name,
                'kind' => $this->account->kind,
                'currency' => $this->account->currency,
            ] : null),
            // when() rather than whenLoaded(), which sends null for a loaded relation that's empty
            'brand' => $this->when($this->relationLoaded('brand'), function () {
                // A transfer leg has no brand; older screens that read brand.name show "Transfer"
                if ($this->resource->isLeg()) {
                    return [
                        'id' => null,
                        'name' => TransferSummary::TRANSFER,
                        'category' => null,
                    ];
                }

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
            // Null for a standard transaction; for a leg, its transfer: both accounts, both amounts, and whether it
            // waits for its other side or is one-sided on purpose (lists load it with Transaction::loadTransfers())
            'transfer' => TransferSummary::of($this->resource),
        ];
    }
}

