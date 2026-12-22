<?php

namespace App\Http\Commands\Account\DeleteAccountCommand;

readonly class DeleteAccountCommand
{
    public function __construct(
        public int $id
    ) {}
}
