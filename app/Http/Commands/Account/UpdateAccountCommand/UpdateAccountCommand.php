<?php

namespace App\Http\Commands\Account\UpdateAccountCommand;

readonly class UpdateAccountCommand
{
    public function __construct(
        public int $id,
        public array $data
    ) {}
}
