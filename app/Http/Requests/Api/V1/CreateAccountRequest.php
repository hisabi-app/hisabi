<?php

namespace App\Http\Requests\Api\V1;

use App\Domains\Account\Models\Account;
use App\Domains\Currency\Services\ExchangeRates;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            ...self::accountRules(),
            // The first check, as the screen shows it (owed for a debt), at the end of `on` (today without it)
            'balance' => 'nullable|numeric|gt:-1000000000000|lt:1000000000000|decimal:0,3',
            'on' => 'nullable|date_format:Y-m-d',
            // The owner's own wall-clock time, sent only when `on` is their today: the check sits there instead of at 23:59:59
            'time' => 'nullable|date_format:H:i:s',
        ];
    }

    /**
     * The fields an account is made or edited with; each number belongs to one account only, which AccountService checks.
     */
    public static function accountRules(bool $partly = false): array
    {
        $required = $partly ? 'sometimes|required' : 'required';

        return [
            'name' => "{$required}|string|max:60",
            'kind' => [...explode('|', $required), Rule::in(Account::KINDS)],
            // The main currency without it; changed only while the account has no transactions (AccountService)
            'currency' => ['sometimes', 'nullable', 'string', Rule::in(ExchangeRates::options())],
            'numbers' => 'sometimes|nullable|array|max:50',
            'numbers.*' => 'distinct|regex:/^\d{3,6}$/',
            // Fits accounts.credit_limit, decimal(15,3)
            'credit_limit' => 'sometimes|nullable|numeric|gte:0|lt:1000000000000|decimal:0,3',
            'statement_day' => 'sometimes|nullable|integer|between:1,31',
            'due_day' => 'sometimes|nullable|integer|between:1,31',
            'exclude_from_totals' => 'sometimes|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'numbers.*.regex' => 'A card or account number is 3 to 6 digits, as the SMS shows them.',
            'numbers.*.distinct' => 'That number is in the list twice.',
            'currency.in' => 'Choose one of the currencies listed.',
        ];
    }
}
