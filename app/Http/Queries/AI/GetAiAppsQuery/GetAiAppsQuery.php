<?php

namespace App\Http\Queries\AI\GetAiAppsQuery;

readonly class GetAiAppsQuery
{
    public function __construct(
        public int $userId
    ) {}
}
