<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Commands\Currency\SetExchangeRateCommand\SetExchangeRateCommand;
use App\Http\Commands\Currency\SetExchangeRateCommand\SetExchangeRateCommandHandler;
use App\Http\Controllers\Controller;
use App\Http\Queries\Currency\GetCurrenciesQuery\GetCurrenciesQuery;
use App\Http\Queries\Currency\GetCurrenciesQuery\GetCurrenciesQueryHandler;
use App\Http\Requests\Api\V1\SetExchangeRateRequest;
use Illuminate\Http\JsonResponse;

class CurrencyController extends Controller
{
    public function index(GetCurrenciesQueryHandler $handler): JsonResponse
    {
        return $handler->handle(new GetCurrenciesQuery)->toResponse();
    }

    // A rate typed in Settings for a currency Frankfurter doesn't cover, for today
    public function setRate(SetExchangeRateRequest $request, SetExchangeRateCommandHandler $handler): JsonResponse
    {
        return $handler->handle(new SetExchangeRateCommand(
            currency: (string) $request->validated('currency'),
            rate: (float) $request->validated('rate'),
        ))->toResponse();
    }
}
