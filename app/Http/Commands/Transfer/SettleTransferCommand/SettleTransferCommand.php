<?php

namespace App\Http\Commands\Transfer\SettleTransferCommand;

readonly class SettleTransferCommand
{
    public function __construct(
        // The leg waiting for its other side
        public int $transactionId,
        // One of: the other side's account, an account the owner doesn't track, or the brand it really was
        public ?int $accountId = null,
        public bool $untracked = false,
        public ?int $brandId = null
    ) {}
}
