<?php

namespace App\Http\Commands\Account\AddBalanceCheckCommand;

readonly class AddBalanceCheckCommand
{
    public function __construct(
        public int $id,
        public float $balance,
        public ?string $on
    ) {}
}
