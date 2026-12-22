<?php

namespace App\Http\Resources;

use App\Domains\Account\Models\Account;
use App\Domains\Transaction\Models\Transaction;

/**
 * What a list says about a transfer leg (TransactionResource's `transfer`, the account activity's): the transfer
 * it's on, both accounts, both amounts, and whether it's still waiting for its other side or one-sided on
 * purpose. Reads what Transaction::loadTransfers() loads, so a list costs a fixed number of queries.
 */
class TransferSummary
{
    public const CARD_PAYMENT = 'Card payment';
    public const LOAN_PAYMENT = 'Loan payment';
    public const TRANSFER = 'Transfer';

    /**
     * @return ?array{id: ?int, label: string, from: ?array, to: ?array, out_transaction_id: ?int, in_transaction_id: ?int, amount: float, received_amount: float, waiting: bool, untracked: bool}
     */
    public static function of(Transaction $leg): ?array
    {
        if (! $leg->isLeg()) {
            return null;
        }

        $transfer = $leg->linkedTransfer();
        $isOut = $leg->direction === Transaction::OUT;
        $out = $isOut ? $leg : $transfer?->outTransaction;
        $in = $isOut ? $transfer?->inTransaction : $leg;
        $to = $in?->account;

        return [
            'id' => $transfer?->id,
            'label' => self::label($to),
            'from' => self::account($out?->account),
            'to' => self::account($to),
            'out_transaction_id' => $out?->id,
            'in_transaction_id' => $in?->id,
            // The out leg's amount (in the from account's currency), or the only leg's; the in leg's (in the to
            // account's), equal to it in one currency
            'amount' => (float) ($out ?? $leg)->amount,
            'received_amount' => (float) ($in ?? $leg)->amount,
            'waiting' => $transfer === null,
            'untracked' => $transfer !== null && $transfer->isOneSided(),
        ];
    }

    // Into a card it's a card payment, into a loan a loan payment
    public static function label(?Account $to): string
    {
        return match ($to?->kind) {
            Account::CREDIT_CARD => self::CARD_PAYMENT,
            Account::LOAN => self::LOAN_PAYMENT,
            default => self::TRANSFER,
        };
    }

    private static function account(?Account $account): ?array
    {
        return $account ? ['id' => $account->id, 'name' => $account->name, 'kind' => $account->kind, 'currency' => $account->currency] : null;
    }
}
