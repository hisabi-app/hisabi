<?php

namespace App\Http\Commands\Account\AssignPastTransactionsCommand;

readonly class AssignPastTransactionsCommand
{
    public function __construct(
        public int $id
    ) {}
}
