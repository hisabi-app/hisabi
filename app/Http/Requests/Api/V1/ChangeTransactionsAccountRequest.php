<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ChangeTransactionsAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'ids' => 'required|array|min:1|max:1000',
            'ids.*' => 'required|integer',
            // An open account, or null to take them off theirs
            'account_id' => ['present', 'nullable', 'integer', Rule::exists('accounts', 'id')->whereNull('closed_on')],
        ];
    }

    public function messages(): array
    {
        return [
            'account_id.exists' => 'That account is closed or no longer exists. Choose another.',
        ];
    }
}
