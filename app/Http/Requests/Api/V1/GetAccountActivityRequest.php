<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class GetAccountActivityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // The cursor the previous page gave
            'before' => ['nullable', 'string', 'regex:/^\d{14}-\d+$/'],
        ];
    }
}
