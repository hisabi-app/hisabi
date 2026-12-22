<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * "Where did it go?" for a leg waiting for its other side: exactly one of the other side's account, an account
 * the owner doesn't track, or the brand it really was.
 */
class SettleTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->whereNull('closed_on')],
            'untracked' => 'nullable|boolean',
            'brand_id' => 'nullable|integer|exists:brands,id',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $chosen = count(array_filter([
                    $this->filled('account_id'),
                    $this->boolean('untracked'),
                    $this->filled('brand_id'),
                ]));

                if ($chosen !== 1) {
                    $validator->errors()->add('account_id', 'Choose one: the other account, an account you don\'t track, or a brand.');
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'account_id.exists' => 'That account is closed or no longer exists. Choose another.',
            'brand_id.exists' => 'That brand no longer exists. Choose another.',
        ];
    }
}
