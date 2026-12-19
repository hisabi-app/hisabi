<?php

namespace App\Http\Queries\AI\GetAiAppsQuery;

use App\Domains\AI\Services\AiAppService;

class GetAiAppsQueryHandler
{
    public function __construct(
        private readonly AiAppService $aiAppService
    ) {}

    public function handle(GetAiAppsQuery $query): GetAiAppsQueryResponse
    {
        return new GetAiAppsQueryResponse($this->aiAppService->connected($query->userId));
    }
}
