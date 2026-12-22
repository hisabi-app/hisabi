<?php

namespace App\Http\Queries\Account\GetAccountActivityQuery;

readonly class GetAccountActivityQuery
{
    public function __construct(
        public int $id,
        public ?string $before
    ) {}
}
