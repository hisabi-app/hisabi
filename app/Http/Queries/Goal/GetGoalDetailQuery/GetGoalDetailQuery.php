<?php

namespace App\Http\Queries\Goal\GetGoalDetailQuery;

readonly class GetGoalDetailQuery
{
    public function __construct(
        public int $id
    ) {}
}
