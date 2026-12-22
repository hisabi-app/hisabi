<?php

namespace App\Http\Commands\Account\AddCheckDifferenceCommand;

readonly class AddCheckDifferenceCommand
{
    public function __construct(
        // The balance check whose gap becomes a transaction
        public int $id
    ) {}
}
