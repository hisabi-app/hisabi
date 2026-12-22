<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class GetGoalBalanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // What categories hold, or what accounts hold: one of the two
            'category_ids' => 'required_without:account_ids|prohibits:account_ids|array|min:1|max:100',
            'category_ids.*' => 'integer|distinct',
            'account_ids' => 'required_without:category_ids|array|min:1|max:100',
            'account_ids.*' => 'integer|distinct',
        ];
    }
}
