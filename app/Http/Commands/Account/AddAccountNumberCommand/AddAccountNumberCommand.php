<?php

namespace App\Http\Commands\Account\AddAccountNumberCommand;

readonly class AddAccountNumberCommand
{
    public function __construct(
        public int $id,
        public string $number
    ) {}
}
