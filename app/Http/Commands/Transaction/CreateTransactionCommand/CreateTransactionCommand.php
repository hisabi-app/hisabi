<?php

namespace App\Http\Commands\Transaction\CreateTransactionCommand;

use App\Models\User;

readonly class CreateTransactionCommand
{
    public function __construct(
        public array $data,
        // Whose Add by hand remembers the account, when one is given
        public ?User $user = null
    ) {}
}
