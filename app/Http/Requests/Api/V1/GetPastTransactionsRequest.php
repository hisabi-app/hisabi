<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class GetPastTransactionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'numbers' => 'nullable|array|max:50',
            'numbers.*' => 'regex:/^\d{3,6}$/',
            // The account being edited, whose own numbers these replace
            'account' => 'nullable|integer|exists:accounts,id',
        ];
    }
}
