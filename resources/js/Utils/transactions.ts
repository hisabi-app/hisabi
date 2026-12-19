import { toAmount } from '@/components/Wallet/format';

export interface TransactionLike {
    amount: number | string;
    brand: {
        id: number | null;
        name: string;
        category: { type: string } | null;
    };
}

// The Ledger only counts EXPENSES as spending (see AGENT.md "Totals and metrics"): a brand with
// no category, or one in another category (income, savings, investment), never adds to this total.
export const daySpent = (items: TransactionLike[]): number =>
    items.filter((item) => item.brand.category?.type === 'EXPENSES').reduce((sum, item) => sum + toAmount(item.amount), 0);
