<?php

namespace App\Http\Commands\Account\AssignPastTransactionsCommand;

use App\Domains\Account\Models\Account;
use App\Http\Resources\AccountResource;
use Illuminate\Http\JsonResponse;

readonly class AssignPastTransactionsCommandResponse
{
    public function __construct(
        private int $moved,
        private Account $account
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'moved' => $this->moved,
            'account' => new AccountResource($this->account),
        ]);
    }
}
