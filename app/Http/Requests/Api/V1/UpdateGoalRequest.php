<?php

namespace App\Http\Requests\Api\V1;

use App\Domains\Goal\Models\Goal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateGoalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'sometimes|required|string|max:255',
            'amount' => 'sometimes|required|numeric|gt:0|lt:1000000000000|decimal:0,3',
            'due_on' => 'sometimes|required|date_format:Y-m-d',
            // Either replaces what the goal tracks: categories, or accounts, never both
            'category_ids' => 'sometimes|required|prohibits:account_ids|array|min:1',
            'category_ids.*' => 'integer|distinct|exists:categories,id',
            'account_ids' => 'sometimes|required|array|min:1',
            'account_ids.*' => 'integer|distinct|exists:accounts,id',
        ];
    }

    public function messages(): array
    {
        return [
            'category_ids.prohibits' => 'A goal tracks categories or accounts, not both.',
        ];
    }

    // A goal keeps its first day, so its last can't come before it
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $goal = Goal::find($this->route('id'));

                if ($goal && $this->filled('due_on') && ! $validator->errors()->has('due_on') && $this->input('due_on') < $goal->starts_on->toDateString()) {
                    $validator->errors()->add('due_on', 'The last day can\'t be before the goal started, on ' . $goal->starts_on->format('j M Y') . '.');
                }
            },
        ];
    }
}
