<?php

namespace App\Http\Commands\Transfer\CreateTransferCommand;

readonly class CreateTransferCommand
{
    public function __construct(
        public int $fromAccountId,
        public int $toAccountId,
        public float $amount,
        // What arrived, when it differs (another currency); the amount without it
        public ?float $receivedAmount,
        // Y-m-d, in the owner's own calendar
        public string $date,
        // The owner's wall-clock time, sent for today so a balance checked earlier today still counts it
        public ?string $time = null,
        public ?string $note = null
    ) {}
}
