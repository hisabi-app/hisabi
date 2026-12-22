<?php

namespace App\Http\Commands\Account\AddAccountNumberCommand;

use App\Domains\Account\Models\Account;
use App\Http\Resources\AccountResource;
use Illuminate\Http\JsonResponse;

readonly class AddAccountNumberCommandResponse
{
    public function __construct(
        private Account $account,
        private int $moved
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'account' => new AccountResource($this->account),
            'moved' => $this->moved,
        ]);
    }
}
