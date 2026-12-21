<?php

namespace App\Http\Commands\Account\DeleteAccountCommand;

use Illuminate\Http\JsonResponse;

readonly class DeleteAccountCommandResponse
{
    public function __construct(
        private array $deleted
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            // Left without an account, never deleted
            'transactions' => count($this->deleted['transaction_ids']),
            'checks' => count($this->deleted['checks']),
        ]);
    }
}
