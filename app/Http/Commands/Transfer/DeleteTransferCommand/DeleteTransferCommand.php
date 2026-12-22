<?php

namespace App\Http\Commands\Transfer\DeleteTransferCommand;

readonly class DeleteTransferCommand
{
    public function __construct(
        public int $id
    ) {}
}
