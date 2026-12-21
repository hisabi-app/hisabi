<?php

namespace App\Http\Queries\Goal\GetGoalBalanceQuery;

readonly class GetGoalBalanceQuery
{
    /**
     * @param int[] $categoryIds
     */
    public function __construct(
        public array $categoryIds
    ) {}
}
