<?php

namespace App\Http\Commands\Account\ReopenAccountCommand;

use App\Domains\Account\Models\Account;
use App\Http\Resources\AccountResource;
use Illuminate\Http\JsonResponse;

readonly class ReopenAccountCommandResponse
{
    public function __construct(
        private Account $account
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'account' => new AccountResource($this->account),
        ]);
    }
}
