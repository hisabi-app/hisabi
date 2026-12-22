import type { AccountSummary } from '@/components/Accounts/types';
import type { Transaction } from '@/components/Home/types';

// "Card payment" into a credit card, "Loan payment" into a loan, else "Transfer"
export type TransferLabel = 'Card payment' | 'Loan payment' | 'Transfer' | string;

// What a leg says about the transfer it's part of (null on a standard transaction)
export interface TransferInfo {
    // null while the leg is waiting for its other side
    id: number | null;
    label: TransferLabel;
    // null when unknown, or on an account you don't track
    from: AccountSummary | null;
    to: AccountSummary | null;
    out_transaction_id: number | null;
    in_transaction_id: number | null;
    // The out leg's amount (or the only leg's)
    amount: number;
    // The in leg's amount: the same in one currency
    received_amount: number | null;
    // No transfer yet: Needs you asks where it went (or came from)
    waiting: boolean;
    // One-sided on purpose: to or from an account you don't track
    untracked: boolean;
}

// A transaction that's one side of a transfer
export type TransferLeg = Pick<Transaction, 'id' | 'amount' | 'note' | 'created_at'> & {
    direction?: Transaction['direction'];
    account?: AccountSummary | null;
    transfer: TransferInfo;
};

// A money-out on one account and a money-in on another that look like one transfer
export interface TransferPair {
    out: Transaction;
    in: Transaction;
}

export interface TransferInput {
    from_account_id: number | null;
    to_account_id: number | null;
    amount: number;
    received_amount?: number;
    // The owner's own day, "Y-m-d"
    created_at: string;
    // "H:i:s", only for today, so a balance checked earlier today still counts it
    time?: string;
    note?: string;
}

// How a waiting leg is settled: on an account (linked or made there), to one you don't track, or not a transfer after all
export type SettleChoice = { account_id: number } | { untracked: true } | { brand_id: number };
