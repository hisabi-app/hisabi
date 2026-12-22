<?php

namespace App\Http\Commands\Transfer\UpdateTransferCommand;

readonly class UpdateTransferCommand
{
    public function __construct(
        public int $id,
        // Each side's account; null only for the side a one-sided transfer doesn't track
        public ?int $fromAccountId,
        public ?int $toAccountId,
        public float $amount,
        public ?float $receivedAmount,
        public string $date,
        public ?string $time = null,
        public ?string $note = null,
        // Whether the note was sent at all: one not sent stays as it is
        public bool $changeNote = false
    ) {}
}
