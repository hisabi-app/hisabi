<?php

namespace App\Http\Commands\Account\AddBalanceCheckCommand;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Http\Resources\AccountResource;
use App\Http\Resources\BalanceCheckResource;
use Illuminate\Http\JsonResponse;

readonly class AddBalanceCheckCommandResponse
{
    public function __construct(
        private BalanceCheck $check,
        private Account $account
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'check' => new BalanceCheckResource($this->check),
            'account' => new AccountResource($this->account),
        ], 201);
    }
}
