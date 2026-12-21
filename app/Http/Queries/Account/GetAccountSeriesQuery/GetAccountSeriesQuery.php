<?php

namespace App\Http\Queries\Account\GetAccountSeriesQuery;

readonly class GetAccountSeriesQuery
{
    public function __construct(
        public int $id,
        public string $period
    ) {}
}
