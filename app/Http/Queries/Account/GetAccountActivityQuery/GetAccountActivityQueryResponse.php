<?php

namespace App\Http\Queries\Account\GetAccountActivityQuery;

use App\Http\Resources\BalanceCheckResource;
use App\Http\Resources\TransactionResource;
use App\Http\Resources\TransferSummary;
use Illuminate\Http\JsonResponse;

readonly class GetAccountActivityQueryResponse
{
    public function __construct(
        private array $activity
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'items' => array_map(fn (array $item) => $item['type'] === 'transaction'
                ? [
                    'type' => 'transaction',
                    'key' => 't-' . $item['transaction']->id,
                    'at' => $item['at']->toIso8601String(),
                    // As the screen shows it: held, or owed for a debt
                    'balance_after' => $item['balance'],
                    'transaction' => [
                        'id' => $item['transaction']->id,
                        'amount' => $item['transaction']->amount,
                        'direction' => $item['transaction']->direction,
                        'created_at' => $item['transaction']->created_at->format('Y-m-d'),
                        'note' => $item['transaction']->note,
                        'brand' => (new TransactionResource($item['transaction']))->resolve()['brand'],
                        // Null for a standard transaction; a leg's transfer, as the lists send it
                        'transfer' => TransferSummary::of($item['transaction']),
                    ],
                ]
                : [
                    'type' => 'check',
                    'key' => 'c-' . $item['check']->id,
                    ...(new BalanceCheckResource($item['check']))->resolve(),
                    // matches, off or accepted (marked right); null when it isn't compared (the first check, or not its day's last on a day that's off)
                    'state' => $item['state'] ?? null,
                    // bank − app as the screen shows it, for the day's last check
                    'difference' => $item['difference'] ?? null,
                ], $this->activity['items']),
            'next' => $this->activity['next'],
        ]);
    }
}
