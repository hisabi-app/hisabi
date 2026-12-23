import { isDebtKind } from '@/components/Accounts/kinds';
import type { AccountKind, AccountSummary } from '@/components/Accounts/types';
import type { Direction } from '@/components/Home/types';

export interface PickerBrand {
    id: number;
    name: string;
    // Its type puts the Expense or Income side's brands first; a brand without one is listed after them
    category?: { id: number; name: string; type?: string } | null;
}

// Expense | Income at the top of Add by hand and Edit
export const DIRECTION_OPTIONS: { value: Direction; label: string }[] = [
    { value: 'out', label: 'Expense' },
    { value: 'in', label: 'Income' },
];

// What Add by hand adds: money out, money in, or money moved between two of your accounts
export type AddType = Direction | 'transfer';

// A transfer needs two open accounts to move between
export const canTransfer = (accounts: unknown[]): boolean => accounts.length >= 2;

// Expense | Income | Transfer, with Transfer only once there are two open accounts
export const addTypeOptions = (accounts: unknown[]): { value: AddType; label: string }[] =>
    canTransfer(accounts) ? [...DIRECTION_OPTIONS, { value: 'transfer', label: 'Transfer' }] : DIRECTION_OPTIONS;

// The accounts To can pick: never the one it comes from
export const toChoices = <T extends { id: number }>(accounts: T[], fromId: number | null | undefined): T[] =>
    accounts.filter((account) => account.id !== fromId);

// "Received" only when the money changes currency on the way (PR 6); an account without one is in the app's
export const needsReceived = (
    accounts: { id: number; currency?: string }[],
    fromId: number | null | undefined,
    toId: number | null | undefined,
    appCurrency?: string | null,
): boolean => {
    const from = accounts.find((account) => account.id === fromId);
    const to = accounts.find((account) => account.id === toId);
    if (!from || !to) return false;

    const fromCurrency = from.currency ?? appCurrency ?? null;
    const toCurrency = to.currency ?? appCurrency ?? null;

    return fromCurrency !== null && toCurrency !== null && fromCurrency !== toCurrency;
};

// An account as a transfer's sides see it: its currency and today's rate (one unit in the app's currency)
interface Rated {
    id: number;
    currency?: string;
    rate?: number | null;
}

const currencyOf = (account: Rated | undefined, appCurrency?: string | null): string => account?.currency ?? appCurrency ?? '';

// What a unit of the account's currency is worth in the app's: today's rate, 1 for the app's own, else unknown
const rateOf = (account: Rated | undefined, appCurrency?: string | null): number | null => {
    if (!account) return null;
    if (account.rate != null && account.rate > 0) return account.rate;

    return currencyOf(account, appCurrency) === (appCurrency ?? '') ? 1 : null;
};

// The two currencies the money goes between, "USD→AED"; what was typed in Received stays while they do
export const currencyPair = (
    accounts: Rated[],
    fromId: number | null | undefined,
    toId: number | null | undefined,
    appCurrency?: string | null,
): string =>
    `${currencyOf(
        accounts.find((account) => account.id === fromId),
        appCurrency,
    )}→${currencyOf(
        accounts.find((account) => account.id === toId),
        appCurrency,
    )}`;

// What arrives in To's currency at today's rates, to the cent: 500 USD into AED at 3.6725 → "1836.25".
// Empty without an amount above zero, or without a rate for either side (then it's typed).
export const receivedAt = (
    amount: string,
    accounts: Rated[],
    fromId: number | null | undefined,
    toId: number | null | undefined,
    appCurrency?: string | null,
): string => {
    const value = Number(amount);
    const from = rateOf(
        accounts.find((account) => account.id === fromId),
        appCurrency,
    );
    const to = rateOf(
        accounts.find((account) => account.id === toId),
        appCurrency,
    );

    if (!(value > 0) || from === null || to === null) return '';

    return (Math.round(((value * from) / to + Number.EPSILON) * 100) / 100).toFixed(2);
};

// What the owner typed in Received, and for which two currencies
export interface ReceivedEdit {
    pair: string;
    value: string;
}

// Received follows the amount at today's rate until it's typed; another pair of currencies starts it over
export const shownReceived = (edit: ReceivedEdit | null, pair: string, prefill: string): string =>
    edit !== null && edit.pair === pair ? edit.value : prefill;

export interface TransferDraft {
    fromId: number | null | undefined;
    toId: number | null | undefined;
    amount: string;
    // Only asked when the currencies differ
    received?: string | null;
    createdAt: string;
    note: string;
}

// Two different accounts, an amount above zero (and what arrived, when asked) and a day
export const transferReady = (draft: TransferDraft, askReceived = false): boolean =>
    draft.fromId != null &&
    draft.toId != null &&
    draft.fromId !== draft.toId &&
    Number(draft.amount) > 0 &&
    draft.createdAt !== '' &&
    (!askReceived || Number(draft.received) > 0);

// What POST /api/v1/transfers takes. Today sits at this moment (`time`), so a balance checked earlier today still counts it (B6).
export const transferPayload = (draft: TransferDraft, today: string, now: string, askReceived = false) => ({
    from_account_id: draft.fromId ?? null,
    to_account_id: draft.toId ?? null,
    amount: Number(draft.amount),
    ...(askReceived ? { received_amount: Number(draft.received) } : {}),
    created_at: draft.createdAt,
    ...(draft.createdAt === today ? { time: now } : {}),
    note: draft.note,
});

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

export interface StartingAccounts {
    accountId: number | null;
    fromId?: number;
    toId?: number;
}

// Where a fresh form starts. On an open account's own page: Expense and Income on it, and a transfer from it, or into it
// for a card or a loan, so paying it is the natural default (from the account last used). Elsewhere, the account last used.
export const startingAccounts = (
    accounts: { id: number; kind: AccountKind }[],
    lastAccountId?: number | null,
    pageAccountId?: number | null,
): StartingAccounts => {
    const lastUsed = defaultAccountId(accounts, lastAccountId);
    const own = accounts.find((account) => account.id === pageAccountId);

    if (!own) return { accountId: lastUsed, fromId: lastUsed ?? undefined };
    if (isDebtKind(own.kind)) return { accountId: own.id, fromId: lastUsed !== null && lastUsed !== own.id ? lastUsed : undefined, toId: own.id };

    return { accountId: own.id, fromId: own.id };
};

// What the edit form can pick: the open accounts, and the transaction's own when it's closed
export const accountChoices = (open: AccountSummary[], current?: AccountSummary | null): AccountSummary[] =>
    current && !open.some((account) => account.id === current.id) ? [...open, current] : open;
