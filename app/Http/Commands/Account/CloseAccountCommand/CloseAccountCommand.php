<?php

namespace App\Http\Commands\Account\CloseAccountCommand;

readonly class CloseAccountCommand
{
    public function __construct(
        public int $id,
        public ?string $on = null
    ) {}
}
