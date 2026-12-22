<?php

namespace App\Http\Commands\Currency\SetExchangeRateCommand;

use App\Domains\Currency\Services\ExchangeRates;
use Illuminate\Support\Facades\DB;

class SetExchangeRateCommandHandler
{
    public function __construct(
        private readonly ExchangeRates $rates
    ) {}

    public function handle(SetExchangeRateCommand $command): SetExchangeRateCommandResponse
    {
        $rate = DB::transaction(fn () => $this->rates->setTyped($command->currency, $command->rate));

        return new SetExchangeRateCommandResponse(
            ['currency' => $rate->currency, 'rate' => (float) $rate->rate, 'day' => substr((string) $rate->day, 0, 10)],
            $this->rates->typed(),
        );
    }
}
