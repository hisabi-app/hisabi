<?php

namespace App\Http\Commands\Account\CreateAccountCommand;

use App\Domains\Account\Models\Account;
use App\Http\Resources\AccountResource;
use Illuminate\Http\JsonResponse;

readonly class CreateAccountCommandResponse
{
    public function __construct(
        private Account $account,
        private array $past
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'account' => new AccountResource($this->account),
            'past' => $this->past,
        ], 201);
    }
}
