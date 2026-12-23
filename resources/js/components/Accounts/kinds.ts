import {
    BankIcon,
    CreditCardIcon,
    HandCoinsIcon,
    HouseLineIcon,
    MoneyIcon,
    PercentIcon,
    TrendUpIcon,
    VaultIcon,
    type Icon,
} from '@phosphor-icons/react';

import type { AccountGroupKey, AccountKind } from './types';

export interface KindLook {
    kind: AccountKind;
    label: string;
    // One line under the label when picking a kind
    hint: string;
    icon: Icon;
}

// In the Accounts page's order: cash and bank, cards, investments, property, other assets, loans
export const KINDS: KindLook[] = [
    { kind: 'current', label: 'Current', hint: 'Salary in, spending out', icon: BankIcon },
    { kind: 'savings', label: 'Savings', hint: 'Money put aside', icon: VaultIcon },
    // WalletIcon is Budgets'
    { kind: 'cash', label: 'Cash', hint: 'Notes in your wallet', icon: MoneyIcon },
    { kind: 'credit_card', label: 'Credit card', hint: 'Spending you pay back', icon: CreditCardIcon },
    { kind: 'investment', label: 'Investment', hint: 'Stocks, funds, crypto', icon: TrendUpIcon },
    { kind: 'property', label: 'Property', hint: 'A home or land', icon: HouseLineIcon },
    // Yours, but not cash or an investment: counted in net worth only
    { kind: 'other', label: 'Other asset', hint: 'Paid ahead, deposits, money lent', icon: HandCoinsIcon },
    { kind: 'loan', label: 'Loan', hint: 'A mortgage or car loan', icon: PercentIcon },
];

// The Accounts page's groups, in its order (the server's Account::GROUP_LABELS)
export const GROUPS: { key: AccountGroupKey; label: string }[] = [
    { key: 'cash', label: 'Cash and bank' },
    { key: 'cards', label: 'Cards' },
    { key: 'investments', label: 'Investments' },
    { key: 'property', label: 'Property' },
    { key: 'other', label: 'Other assets' },
    { key: 'loans', label: 'Loans' },
];

export const kindLook = (kind: AccountKind | string): KindLook => KINDS.find((look) => look.kind === kind) ?? KINDS[0];

export const isDebtKind = (kind: AccountKind) => kind === 'credit_card' || kind === 'loan';

// SMS name these by their card or account number
export const hasNumbers = (kind: AccountKind) => kind === 'current' || kind === 'savings' || kind === 'cash' || kind === 'credit_card';

export const hasDueDay = (kind: AccountKind) => kind === 'credit_card' || kind === 'loan';

// What its balance is called: owed for debts, a value for what's valued by hand
export const balanceWord = (kind: AccountKind): 'Balance' | 'Owed' | 'Value' => {
    if (isDebtKind(kind)) return 'Owed';
    if (kind === 'investment' || kind === 'property' || kind === 'other') return 'Value';

    return 'Balance';
};
