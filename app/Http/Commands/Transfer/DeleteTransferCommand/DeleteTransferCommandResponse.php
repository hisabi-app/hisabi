<?php

namespace App\Http\Commands\Transfer\DeleteTransferCommand;

use Illuminate\Http\JsonResponse;

readonly class DeleteTransferCommandResponse
{
    /**
     * @param  array<int, int>  $deleted  the legs' ids
     */
    public function __construct(
        private array $deleted
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json(['deleted' => $this->deleted]);
    }
}
