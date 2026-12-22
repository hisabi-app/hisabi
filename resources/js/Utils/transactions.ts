import { amount, isForeign, toAmount } from '@/components/Wallet/format';

export interface TransactionLike {
    // In its account's currency
    amount: number | string;
    // In the app's currency, which totals add up (null while its currency has no rate); missing from older servers
    base_amount?: number | string | null;
    brand: {
        id: number | null;
        name: string;
        category: { type: string } | null;
    };
    // Missing from older servers
    direction?: 'out' | 'in';
}

// The Ledger only counts EXPENSES as spending (see AGENT.md "Totals and metrics"): a brand with
// no category, or one in another category (income, savings, investment), never adds to this total.
// Added up in the app's currency: base_amount where the server sends it, as the Ledger does.
export const daySpent = (items: TransactionLike[]): number =>
    items
        .filter((item) => item.brand.category?.type === 'EXPENSES')
        .reduce((sum, item) => sum + toAmount(item.base_amount !== undefined ? item.base_amount : item.amount), 0);

// Money that came in: the bank's direction when the server sends it, read together with the amount's own
// sign (a refund on a spending brand is stored negative with direction out, B5 — direction and sign disagreeing
// means it actually moved the other way), else what the brand's category says, as before accounts
export const isMoneyIn = (item: Pick<TransactionLike, 'amount' | 'brand' | 'direction'>): boolean =>
    item.direction ? (item.direction === 'in') !== toAmount(item.amount) < 0 : item.brand.category?.type === 'INCOME';

// A row's amount, always shown positive: "+1,200.00" for money in, "45.50" for money out
export const rowAmount = (item: Pick<TransactionLike, 'amount' | 'brand' | 'direction'>): string => {
    const value = Math.abs(toAmount(item.amount));

    return `${isMoneyIn(item) ? '+' : ''}${amount(value, 2)}`;
};

// The line under a row's brand, from the parts it has: "Groceries · Everyday · 3 Dec"
export const rowLine = (...parts: (string | null | undefined | false)[]): string => parts.filter(Boolean).join(' · ');

// The code before a row's amount when its account is in another currency than the app's ("USD"), else nothing
export const rowCurrency = (item: { account?: { currency?: string } | null }): string | null =>
    isForeign(item.account?.currency) ? (item.account?.currency ?? null) : null;
