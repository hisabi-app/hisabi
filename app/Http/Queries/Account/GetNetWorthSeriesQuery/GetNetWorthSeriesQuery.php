<?php

namespace App\Http\Queries\Account\GetNetWorthSeriesQuery;

readonly class GetNetWorthSeriesQuery
{
    public function __construct(
        public string $period
    ) {}
}
