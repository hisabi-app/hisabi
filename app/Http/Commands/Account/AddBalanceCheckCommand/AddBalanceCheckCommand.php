<?php

namespace App\Http\Commands\Account\AddBalanceCheckCommand;

readonly class AddBalanceCheckCommand
{
    public function __construct(
        public int $id,
        public float $balance,
        public ?string $on,
        // The owner's own wall-clock time, sent only when $on is their today, so the check sits at that moment
        public ?string $time = null,
    ) {}
}
