<?php

namespace App\Http\Requests\Api\V1;

use App\Domains\Transfer\Models\Transfer;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // The accounts its legs are on already stay allowed after they close, so an old transfer can still be edited
        $current = Transfer::query()
            ->whereKey($this->route('id'))
            ->with(['outTransaction:id,account_id', 'inTransaction:id,account_id'])
            ->first();
        $accountIds = array_values(array_filter([$current?->outTransaction?->account_id, $current?->inTransaction?->account_id]));

        $account = fn () => Rule::exists('accounts', 'id')->where(fn (Builder $query) => $query
            ->whereNull('closed_on')
            ->when($accountIds !== [], fn (Builder $query) => $query->orWhereIn('id', $accountIds)));

        return [
            // Each leg moves to the account given. Null only for a side the transfer doesn't track (it stays
            // one-sided, which TransferService checks); an account for that side makes its leg there
            'from_account_id' => ['present', 'nullable', 'integer', $account()],
            'to_account_id' => ['present', 'nullable', 'integer', 'different:from_account_id', $account()],
            ...CreateTransferRequest::moneyRules(),
        ];
    }

    public function messages(): array
    {
        return (new CreateTransferRequest)->messages();
    }
}
