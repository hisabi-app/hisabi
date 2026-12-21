<?php

namespace App\Http\Commands\Account\DeleteBalanceCheckCommand;

readonly class DeleteBalanceCheckCommand
{
    public function __construct(
        public int $id
    ) {}
}
