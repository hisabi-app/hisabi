<?php

namespace App\Http\Commands\Transfer\UnlinkTransferCommand;

readonly class UnlinkTransferCommand
{
    public function __construct(
        public int $id
    ) {}
}
