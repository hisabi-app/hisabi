<?php

namespace App\Http\Requests\Api\V1;

use App\Domains\Currency\Services\ExchangeRates;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SetExchangeRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['currency' => strtoupper((string) $this->route('currency'))]);
    }

    public function rules(): array
    {
        return [
            'currency' => ['required', 'string', Rule::in(ExchangeRates::options())],
            // One unit of the currency in the main one; fits exchange_rates.rate, decimal(20,10)
            'rate' => 'required|numeric|gt:0|lt:10000000000|decimal:0,10',
        ];
    }

    /**
     * The main currency is 1, and one pegged to the dollar has its rate already.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $currency = (string) $this->input('currency');

                if ($currency === ExchangeRates::main()) {
                    $validator->errors()->add('currency', "{$currency} is the app's own currency: everything is counted in it.");
                } elseif (ExchangeRates::pegged($currency) !== null) {
                    $validator->errors()->add('currency', "{$currency} is pegged to the dollar, so its rate is fixed.");
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'currency.in' => 'Choose one of the currencies listed.',
            'rate.required' => 'Type what one unit is worth.',
            'rate.numeric' => 'The rate is a number, like 12.05.',
            'rate.gt' => 'The rate is more than 0.',
            'rate.lt' => 'That rate is too large.',
            'rate.decimal' => 'The rate has 10 decimals at most.',
        ];
    }
}
