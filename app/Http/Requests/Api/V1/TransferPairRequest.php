<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Two transactions to link as a transfer, or to never suggest as one again: the money out and the money in.
 */
class TransferPairRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'out_transaction_id' => 'required|integer|exists:transactions,id',
            'in_transaction_id' => 'required|integer|different:out_transaction_id|exists:transactions,id',
        ];
    }

    public function messages(): array
    {
        return [
            'out_transaction_id.exists' => 'That transaction no longer exists. Reload and try again.',
            'in_transaction_id.exists' => 'That transaction no longer exists. Reload and try again.',
            'in_transaction_id.different' => 'Pick two different transactions: one money out, one money in.',
        ];
    }
}
