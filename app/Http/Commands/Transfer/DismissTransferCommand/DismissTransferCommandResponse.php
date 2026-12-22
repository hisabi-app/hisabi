<?php

namespace App\Http\Commands\Transfer\DismissTransferCommand;

use Illuminate\Http\Response;

readonly class DismissTransferCommandResponse
{
    public function toResponse(): Response
    {
        return response()->noContent();
    }
}
