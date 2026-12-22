<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    // Only the fields given change; the balance changes through a check
    public function rules(): array
    {
        return CreateAccountRequest::accountRules(partly: true);
    }

    public function messages(): array
    {
        return (new CreateAccountRequest)->messages();
    }
}
