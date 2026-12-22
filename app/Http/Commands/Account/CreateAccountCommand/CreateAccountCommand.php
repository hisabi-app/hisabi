<?php

namespace App\Http\Commands\Account\CreateAccountCommand;

readonly class CreateAccountCommand
{
    public function __construct(
        public array $data
    ) {}
}
