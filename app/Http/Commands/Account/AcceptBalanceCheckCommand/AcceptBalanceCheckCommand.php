<?php

namespace App\Http\Commands\Account\AcceptBalanceCheckCommand;

readonly class AcceptBalanceCheckCommand
{
    public function __construct(
        // The balance check the owner says is right
        public int $id
    ) {}
}
