<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class GlassesRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Only a token made for the glasses: tokenCan() would also pass an unscoped (*) token
        $abilities = $this->user()?->currentAccessToken()?->abilities ?? [];

        return in_array('glasses:read', $abilities, true);
    }

    public function rules(): array
    {
        return [];
    }
}
