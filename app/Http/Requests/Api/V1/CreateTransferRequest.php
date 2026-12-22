<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Two different open accounts
            'from_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->whereNull('closed_on')],
            'to_account_id' => ['required', 'integer', 'different:from_account_id', Rule::exists('accounts', 'id')->whereNull('closed_on')],
            ...self::moneyRules(),
        ];
    }

    /**
     * The amounts, the day, the time and the note a transfer is made or changed with.
     */
    public static function moneyRules(): array
    {
        return [
            // Fits transactions.amount, decimal(15,3)
            'amount' => 'required|numeric|gt:0|lt:1000000000000',
            // What arrived, when it differs (another currency); the amount without it
            'received_amount' => 'nullable|numeric|gt:0|lt:1000000000000',
            // The owner's own calendar day
            'created_at' => 'required|date_format:Y-m-d',
            // The owner's wall-clock time, sent for today so a balance checked earlier today still counts it
            'time' => 'nullable|date_format:H:i:s,H:i',
            'note' => 'nullable|string|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'from_account_id.required' => 'Pick the account it came from.',
            'from_account_id.present' => 'Pick the account it came from.',
            'to_account_id.required' => 'Pick the account it went to.',
            'to_account_id.present' => 'Pick the account it went to.',
            'from_account_id.exists' => 'That account is closed or no longer exists. Choose another.',
            'to_account_id.exists' => 'That account is closed or no longer exists. Choose another.',
            'to_account_id.different' => 'A transfer moves money between two different accounts.',
            'amount.gt' => 'The amount is more than 0.',
            'received_amount.gt' => 'The amount received is more than 0.',
            'created_at.date_format' => 'The date is YYYY-MM-DD.',
            'time.date_format' => 'The time is HH:MM:SS.',
        ];
    }
}
