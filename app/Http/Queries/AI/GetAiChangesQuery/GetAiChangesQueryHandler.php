<?php

namespace App\Http\Queries\AI\GetAiChangesQuery;

use App\Domains\AI\Services\ChangeLog;

class GetAiChangesQueryHandler
{
    public function __construct(
        private readonly ChangeLog $changeLog
    ) {}

    public function handle(GetAiChangesQuery $query): GetAiChangesQueryResponse
    {
        return new GetAiChangesQueryResponse($this->changeLog->latest($query->limit));
    }
}
