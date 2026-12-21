<?php

namespace App\Http\Commands\Account\UpdateAccountCommand;

use App\Domains\Account\Models\Account;
use App\Http\Resources\AccountResource;
use Illuminate\Http\JsonResponse;

readonly class UpdateAccountCommandResponse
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
        ]);
    }
}
