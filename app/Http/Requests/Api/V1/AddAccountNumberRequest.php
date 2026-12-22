<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class AddAccountNumberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    // A number as the SMS shows it; that it's on no other account, AccountService checks
    public function rules(): array
    {
        return [
            'number' => ['required', 'regex:/^\d{3,6}$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'number.required' => 'Give the card or account number.',
            'number.regex' => 'A card or account number is 3 to 6 digits, as the SMS shows them.',
        ];
    }
}
