<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class ChangeTransactionsBrandRequest extends FormRequest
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
            'brand_id' => 'required|integer|exists:brands,id',
        ];
    }
}
