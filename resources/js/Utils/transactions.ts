import { amount, toAmount } from '@/components/Wallet/format';

export interface TransactionLike {
    amount: number | string;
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
export const daySpent = (items: TransactionLike[]): number =>
    items.filter((item) => item.brand.category?.type === 'EXPENSES').reduce((sum, item) => sum + toAmount(item.amount), 0);

// Money that came in: the bank's direction when the server sends it (a refund on a spending brand
// came in too), else what the brand's category says, as before accounts
export const isMoneyIn = (item: Pick<TransactionLike, 'brand' | 'direction'>): boolean =>
    item.direction ? item.direction === 'in' : item.brand.category?.type === 'INCOME';

// A row's amount: "+1,200.00" for money in, "45.50" for money out
export const rowAmount = (item: Pick<TransactionLike, 'amount' | 'brand' | 'direction'>): string => {
    const value = toAmount(item.amount);

    return `${isMoneyIn(item) && value > 0 ? '+' : ''}${amount(value, 2)}`;
};

// The line under a row's brand, from the parts it has: "Groceries · Everyday · 3 Dec"
export const rowLine = (...parts: (string | null | undefined | false)[]): string => parts.filter(Boolean).join(' · ');
