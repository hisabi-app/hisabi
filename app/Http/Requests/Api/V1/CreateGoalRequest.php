<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class CreateGoalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            // Fits goals.amount, decimal(15,3)
            'amount' => 'required|numeric|gt:0|lt:1000000000000|decimal:0,3',
            // The owner's own today, from the form: the server's day can be another one
            'starts_on' => 'required|date_format:Y-m-d',
            'due_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on',
            // A goal tracks categories or accounts, exactly one of the two
            'category_ids' => 'required_without:account_ids|prohibits:account_ids|array|min:1',
            'category_ids.*' => 'integer|distinct|exists:categories,id',
            'account_ids' => 'required_without:category_ids|array|min:1',
            'account_ids.*' => 'integer|distinct|exists:accounts,id',
        ];
    }

    public function messages(): array
    {
        return [
            'category_ids.required_without' => 'Pick the categories or the accounts the goal tracks.',
            'account_ids.required_without' => 'Pick the categories or the accounts the goal tracks.',
            'category_ids.prohibits' => 'A goal tracks categories or accounts, not both.',
        ];
    }
}
