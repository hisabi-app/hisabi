<?php

namespace App\Http\Queries\Account\GetAccountQuery;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Http\Resources\AccountResource;
use App\Http\Resources\BalanceCheckResource;
use Illuminate\Http\JsonResponse;

readonly class GetAccountQueryResponse
{
    public function __construct(
        private Account $account,
        private ?BalanceCheck $lastCheck,
        private array $counts,
        private array $standing,
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'account' => new AccountResource($this->account),
            'last_check' => $this->lastCheck ? new BalanceCheckResource($this->lastCheck) : null,
            // What deleting it would leave without an account, and remove
            'counts' => $this->counts,
            // matches, off (the latest gap not marked right, with its day, bank − app and check) or none
            'status' => $this->standing['status'],
            // A card's payment while it's due soon: what's left to pay and the day
            'due' => $this->standing['due'],
        ]);
    }
}
