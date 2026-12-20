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
            'category_ids' => 'required|array|min:1',
            'category_ids.*' => 'integer|distinct|exists:categories,id',
        ];
    }
}
