<?php

namespace App\Http\Commands\Account\ReopenAccountCommand;

readonly class ReopenAccountCommand
{
    public function __construct(
        public int $id
    ) {}
}
