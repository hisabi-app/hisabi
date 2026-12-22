<?php

namespace App\Http\Commands\Account\AddCheckDifferenceCommand;

readonly class AddCheckDifferenceCommand
{
    public function __construct(
        // The balance check whose gap becomes a transaction
        public int $id,
        // Bank − app as the screen showed it (B3): the server refuses a stale one
        public float $difference,
    ) {}
}
