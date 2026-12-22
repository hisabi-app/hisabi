<?php

namespace App\Http\Commands\Transfer\DismissTransferCommand;

readonly class DismissTransferCommand
{
    public function __construct(
        public int $outTransactionId,
        public int $inTransactionId
    ) {}
}
