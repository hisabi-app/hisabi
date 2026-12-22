<?php

namespace App\Http\Commands\Transfer\LinkTransferCommand;

readonly class LinkTransferCommand
{
    public function __construct(
        public int $outTransactionId,
        public int $inTransactionId
    ) {}
}
