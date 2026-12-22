<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class AddBalanceCheckRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // As the screen shows it: held, or owed for a debt. Fits balance_checks.balance, decimal(15,3)
            'balance' => 'required|numeric|gt:-1000000000000|lt:1000000000000|decimal:0,3',
            // The owner's own day, today without it; the check sits at its end
            'on' => 'nullable|date_format:Y-m-d',
            // The owner's own wall-clock time, sent only when `on` is their today: the check sits there instead of at 23:59:59
            'time' => 'nullable|date_format:H:i:s',
        ];
    }
}
