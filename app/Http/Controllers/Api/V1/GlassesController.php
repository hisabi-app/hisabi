<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Queries\Glasses\GetGlassesWidgetQuery\GetGlassesWidgetQuery;
use App\Http\Queries\Glasses\GetGlassesWidgetQuery\GetGlassesWidgetQueryHandler;
use App\Http\Queries\Kiosk\GetKioskSummaryQuery\GetKioskSummaryQuery;
use App\Http\Queries\Kiosk\GetKioskSummaryQuery\GetKioskSummaryQueryHandler;
use App\Http\Requests\Api\V1\GlassesRequest;
use Illuminate\Http\JsonResponse;

class GlassesController extends Controller
{
    public function __construct(
        private readonly GetKioskSummaryQueryHandler $getKioskSummaryQueryHandler,
        private readonly GetGlassesWidgetQueryHandler $getGlassesWidgetQueryHandler
    ) {}

    /**
     * What the glasses app shows: the wall kiosk's summary, the same shape as /api/v1/kiosk.
     */
    public function index(GlassesRequest $request): JsonResponse
    {
        $query = new GetKioskSummaryQuery();

        return $this->getKioskSummaryQueryHandler->handle($query)->toResponse();
    }

    public function widget(GlassesRequest $request): JsonResponse
    {
        $query = new GetGlassesWidgetQuery();

        return $this->getGlassesWidgetQueryHandler->handle($query)->toResponse();
    }
}
