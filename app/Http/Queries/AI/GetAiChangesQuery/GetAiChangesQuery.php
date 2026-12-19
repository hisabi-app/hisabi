<?php

namespace App\Http\Queries\AI\GetAiChangesQuery;

readonly class GetAiChangesQuery
{
    public function __construct(
        public int $limit = 5
    ) {}
}
