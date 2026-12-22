<?php

namespace App\Http\Queries\Brand\GetMoveToAccountPreviewQuery;

use App\Domains\Transfer\Services\TransferService;

class GetMoveToAccountPreviewQueryHandler
{
    public function __construct(
        private readonly TransferService $transferService
    ) {}

    public function handle(GetMoveToAccountPreviewQuery $query): GetMoveToAccountPreviewQueryResponse
    {
        return new GetMoveToAccountPreviewQueryResponse(
            $this->transferService->previewMove($query->brandId, $query->accountId, $query->other)
        );
    }
}
