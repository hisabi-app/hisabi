<?php

namespace App\Http\Queries\Brand\GetMoveToAccountPreviewQuery;

use Illuminate\Http\JsonResponse;

readonly class GetMoveToAccountPreviewQueryResponse
{
    /**
     * @param array{count: int, into: array{count: int, total: float}, out_of: array{count: int, total: float}, earliest: ?string, latest: ?string, already_on_accounts: int} $preview
     */
    public function __construct(
        private array $preview
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json($this->preview);
    }
}
