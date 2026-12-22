<?php

namespace App\Http\Queries\Account\GetAccountsQuery;

use App\Http\Resources\AccountResource;
use Illuminate\Http\JsonResponse;

readonly class GetAccountsQueryResponse
{
    public function __construct(
        private array $overview
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'currency' => config('hisabi.currency'),
            'net_worth' => $this->overview['net_worth'],
            'groups' => array_map(fn (array $group) => [
                'key' => $group['key'],
                'label' => $group['label'],
                'total' => $group['total'],
                'accounts' => AccountResource::collection($group['accounts']),
            ], $this->overview['groups']),
            'closed' => AccountResource::collection($this->overview['closed']),
        ]);
    }
}
