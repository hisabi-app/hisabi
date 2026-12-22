<?php

namespace App\Http\Requests\Api\V1;

use App\Domains\Transaction\Models\Transaction;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // The account it's on already stays allowed after it closes, so an old transaction can still be edited
        $current = Transaction::query()->whereKey($this->route('transaction'))->value('account_id');

        return [
            'amount' => 'required|numeric|min:0',
            'brand_id' => 'required|integer|exists:brands,id',
            'created_at' => 'required|date',
            'note' => 'nullable|string|max:1000',
            // Left as it is when not sent; null takes the transaction off its account
            'account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where(fn (Builder $query) => $query
                ->whereNull('closed_on')
                ->when($current !== null, fn (Builder $query) => $query->orWhere('id', $current)))],
            // Left as it is when not sent
            'direction' => ['nullable', Rule::in([Transaction::OUT, Transaction::IN])],
        ];
    }

    public function messages(): array
    {
        return (new CreateTransactionRequest)->messages();
    }
}
