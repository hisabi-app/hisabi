<?php

namespace App\Http\Queries\Goal\GetGoalBalanceQuery;

readonly class GetGoalBalanceQuery
{
    /**
     * @param int[] $categoryIds
     * @param int[] $accountIds What a goal over accounts would start from, instead
     */
    public function __construct(
        public array $categoryIds,
        public array $accountIds = [],
    ) {}
}
