import type { AccountSummary } from '@/components/Accounts/types';
import type { Direction } from '@/components/Home/types';

export interface PickerBrand {
    id: number;
    name: string;
    // Its type puts the Expense or Income side's brands first; a brand without one is listed after them
    category?: { id: number; name: string; type?: string } | null;
}

// Expense | Income at the top of Add by hand and Edit (PR 3 adds Transfer)
export const DIRECTION_OPTIONS: { value: Direction; label: string }[] = [
    { value: 'out', label: 'Expense' },
    { value: 'in', label: 'Income' },
];

// What a brand's category says on its own: Income brands bring money in, the rest take it out
export const naturalDirection = (type?: string | null): Direction => (type === 'INCOME' ? 'in' : 'out');

// A transaction's direction as the edit form starts it: the server's, or, from an older server, its brand's —
// flipped when the amount is negative (B5: a refund, or its mirror, is stored that way), since the form always
// shows a positive amount and lets Expense/Income say which way the money actually moved
export const directionOf = (transaction: {
    direction?: Direction;
    amount?: number | string;
    brand?: { category?: { type?: string } | null } | null;
}): Direction => {
    const direction = transaction.direction ?? naturalDirection(transaction.brand?.category?.type);
    const amount = typeof transaction.amount === 'string' ? Number(transaction.amount) : transaction.amount;

    return amount != null && amount < 0 ? (direction === 'out' ? 'in' : 'out') : direction;
};

const FIRST: Record<Direction, string> = { out: 'EXPENSES', in: 'INCOME' };

// That side's brands first (spending brands for Expense, income brands for Income), each group in its own order
export const brandsFirst = <T extends PickerBrand>(brands: T[], direction: Direction): T[] => {
    const type = FIRST[direction];

    return [...brands.filter((brand) => brand.category?.type === type), ...brands.filter((brand) => brand.category?.type !== type)];
};

// The account Add by hand starts on: the one last used there while it's still open, else none
export const defaultAccountId = (accounts: { id: number }[], lastAccountId?: number | null): number | null =>
    lastAccountId != null && accounts.some((account) => account.id === lastAccountId) ? lastAccountId : null;

// What the edit form can pick: the open accounts, and the transaction's own when it's closed
export const accountChoices = (open: AccountSummary[], current?: AccountSummary | null): AccountSummary[] =>
    current && !open.some((account) => account.id === current.id) ? [...open, current] : open;
