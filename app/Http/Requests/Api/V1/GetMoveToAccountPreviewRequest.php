<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class GetMoveToAccountPreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'account_id' => 'required|integer',
            // waiting, untracked or account:<id>; waiting without it
            'other' => 'nullable|string|max:40',
        ];
    }
}
