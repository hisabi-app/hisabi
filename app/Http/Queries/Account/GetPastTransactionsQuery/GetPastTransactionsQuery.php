<?php

namespace App\Http\Queries\Account\GetPastTransactionsQuery;

readonly class GetPastTransactionsQuery
{
    public function __construct(
        public array $numbers,
        public ?int $accountId
    ) {}
}
