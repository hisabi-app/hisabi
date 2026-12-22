<?php

namespace App\Http\Commands\Transaction\ChangeTransactionsAccountCommand;

readonly class ChangeTransactionsAccountCommand
{
    public function __construct(
        /** @var int[] */
        public array $ids,
        // null takes them off their account
        public ?int $accountId
    ) {}
}
