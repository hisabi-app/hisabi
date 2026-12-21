<?php

namespace App\Http\Requests\Api\V1;

use App\Domains\Account\Services\AccountService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GetNetWorthSeriesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'period' => ['sometimes', Rule::in(AccountService::NET_WORTH_PERIODS)],
        ];
    }
}
