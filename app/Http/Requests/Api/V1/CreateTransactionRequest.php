<?php

namespace App\Http\Requests\Api\V1;

use App\Domains\Transaction\Models\Transaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount' => 'required|numeric|min:0',
            'brand_id' => 'required|integer|exists:brands,id',
            'created_at' => 'required|date',
            'note' => 'nullable|string|max:1000',
            // An open account, or none
            'account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->whereNull('closed_on')],
            // Without it, money in for an income brand and out for the rest
            'direction' => ['nullable', Rule::in([Transaction::OUT, Transaction::IN])],
        ];
    }

    public function messages(): array
    {
        return [
            'account_id.exists' => 'That account is closed or no longer exists. Choose another.',
            'direction.in' => 'The direction is out or in.',
        ];
    }
}
