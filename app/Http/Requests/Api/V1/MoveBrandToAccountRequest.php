<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class MoveBrandToAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'account_id' => 'required|integer',
            // waiting, untracked, or another account's id (TransferService checks which)
            'other' => ['required', function (string $attribute, mixed $value, \Closure $fail) {
                if ((! is_string($value) || strlen($value) > 40) && ! is_int($value)) {
                    $fail('Say where the money came from: another account, an account you don\'t track, or later.');
                }
            }],
        ];
    }

    public function messages(): array
    {
        return [
            'account_id.required' => 'Pick the account they move into.',
            'other.required' => 'Say where the money came from: another account, an account you don\'t track, or later.',
        ];
    }
}
