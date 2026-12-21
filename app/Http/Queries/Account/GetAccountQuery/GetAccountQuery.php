<?php

namespace App\Http\Queries\Account\GetAccountQuery;

readonly class GetAccountQuery
{
    public function __construct(
        public int $id
    ) {}
}
