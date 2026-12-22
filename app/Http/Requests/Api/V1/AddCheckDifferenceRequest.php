<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class AddCheckDifferenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Bank − app, as the screen showed when "Add the difference" was tapped (B3): the server checks it's still so
            'difference' => 'required|numeric',
        ];
    }
}
