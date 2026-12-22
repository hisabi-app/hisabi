import { differenceInCalendarDays, format, getDaysInMonth, isSameYear, parseISO, startOfDay } from 'date-fns';

import { amount, isForeign, mainCurrency } from '@/components/Wallet/format';
import type { Account, AccountDue, AccountStatus, CheckSource, CheckState } from './types';

// 1 → "1st", 22 → "22nd", 13 → "13th"
export const ordinal = (day: number): string => {
    const suffixes = ['th', 'st', 'nd', 'rd'];
    const rest = day % 100;

    return `${day}${suffixes[(rest - 20) % 10] ?? suffixes[rest] ?? suffixes[0]}`;
};

// The day as the server wrote it. Times are the owner's wall clock stored as UTC, so "2026-12-03T23:59:59Z"
// is the 3rd wherever the browser is; converting it to the browser's zone would move it a day east of UTC.
export const dayOf = (value: string): Date => parseISO(value.slice(0, 10));

// "3 Dec", with the year when it isn't this one
export const dayLabel = (value: string | Date, today = new Date()): string => {
    const day = typeof value === 'string' ? dayOf(value) : value;

    return format(day, isSameYear(day, today) ? 'd MMM' : 'd MMM yyyy');
};

// The day of the month, or the month's last day when it's shorter (a 31st in February is the 28th)
const dayIn = (year: number, month: number, day: number) => new Date(year, month, Math.min(day, getDaysInMonth(new Date(year, month, 1))));

// The next due date on or after today
export const nextDue = (dueDay: number, today = new Date()): Date => {
    const start = startOfDay(today);
    const thisMonth = dayIn(start.getFullYear(), start.getMonth(), dueDay);

    return thisMonth >= start ? thisMonth : dayIn(start.getFullYear(), start.getMonth() + 1, dueDay);
};

// "Due 5 Jan"
export const dueLabel = (dueDay: number, today = new Date()): string => `Due ${format(nextDue(dueDay, today), 'd MMM')}`;

// "••5678"
export const lastDigits = (numbers: string[] | null | undefined): string | null => (numbers?.[0] ? `••${numbers[0]}` : null);

// An amount with a real minus sign when it's below zero: "−120.00"
export const signedAmount = (value: number, decimals = 0): string => {
    const text = amount(Math.abs(value), decimals);

    return value < 0 && text !== amount(0, decimals) ? `−${text}` : text;
};

// The sidebar's whole-number balance: what the account adds to net worth, so debts read "−3,240"
export const sidebarAmount = (shown: number, isDebt: boolean): string => signedAmount(isDebt ? -shown : shown);

// An account's balance with what it takes to say it in the app's currency
interface Priced {
    shown: number;
    currency?: string | null;
    balance_main?: number | null;
    rate?: number | null;
}

// What an account's balance (shown units) comes to in the app's currency: shown itself for an account in it, else
// the server's balance_main, else shown at today's rate; null while its currency has no rate at all
export const shownInMain = (account: Priced, main = mainCurrency()): number | null => {
    if (!isForeign(account.currency, main)) return account.shown;
    if (account.balance_main != null) return account.balance_main;
    if (account.rate != null) return account.shown * account.rate;

    return null;
};

// A foreign account the server says has no rate at all: left out of net worth until one is typed in Settings
export const lacksRate = (account: Priced, main = mainCurrency()): boolean =>
    isForeign(account.currency, main) && shownInMain(account, main) === null && (account.rate === null || account.balance_main === null);

// The sidebar's figure: the app's currency, so the list adds up; with no rate yet, its own amount with its code
export const sidebarFigure = (account: Priced & { is_debt: boolean }, main = mainCurrency()): { text: string; currency: string | null } => {
    const value = shownInMain(account, main);

    return value !== null
        ? { text: sidebarAmount(value, account.is_debt), currency: null }
        : { text: sidebarAmount(account.shown, account.is_debt), currency: account.currency ?? null };
};

// Under a foreign account's own amount, muted: "AED 67,574.00", or "No rate yet"; nothing for one in the app's currency
export const mainValueLine = (account: Priced, main = mainCurrency()): string | null => {
    if (!isForeign(account.currency, main)) return null;

    const value = shownInMain(account, main);

    return value === null ? 'No rate yet' : `${main} ${signedAmount(value, 2)}`;
};

type LinedAccount = Pick<Account, 'kind' | 'numbers' | 'due_day' | 'closed_on' | 'exclude_from_totals' | 'off_by' | 'due'>;

// What the line under an account's name leads with, and whether it's a warning: closed, off from the bank, a card's
// payment due soon, its next due date, or its first number
export const accountLead = (account: LinedAccount, today = new Date()): { text: string; warning: boolean } | null => {
    const digits = lastDigits(account.numbers);

    if (account.closed_on) return { text: `Closed ${dayLabel(account.closed_on, today)}`, warning: false };
    if (account.off_by) return { text: offBy(account.off_by.difference), warning: true };
    if (account.due) return { text: dueLine(account.due), warning: false };
    if ((account.kind === 'credit_card' || account.kind === 'loan') && account.due_day)
        return { text: dueLabel(account.due_day, today), warning: false };
    if (digits) return { text: digits, warning: false };

    return null;
};

// The line under an account's name on the Accounts page
export const accountLine = (account: LinedAccount, today = new Date()): string =>
    [accountLead(account, today)?.text, account.exclude_from_totals && 'Not in net worth'].filter(Boolean).join(' · ');

// An account's page; one that's off opens at the check that's off
export const accountHref = (account: Pick<Account, 'id' | 'off_by'>): string =>
    account.off_by ? checkHref(account.id, account.off_by.check_id) : `/accounts/${account.id}`;

// "16,760 of 20,000 available", or how far past the limit it is
export const limitLine = (available: number, limit: number): string =>
    available < 0 ? `Over the limit by ${amount(-available, 2)}` : `${amount(available)} of ${amount(limit)} available`;

// How much of the limit a part (what's owed) takes, 0 to 100
export const limitPercentage = (part: number, limit: number): number => (limit > 0 ? Math.max(0, Math.min(100, (part / limit) * 100)) : 0);

// "Statement on the 24th · due on the 5th"
export const cycleLine = (statementDay: number | null, dueDay: number | null): string | null => {
    if (statementDay && dueDay) return `Statement on the ${ordinal(statementDay)} · due on the ${ordinal(dueDay)}`;
    if (statementDay) return `Statement on the ${ordinal(statementDay)}`;
    if (dueDay) return `Due on the ${ordinal(dueDay)}`;

    return null;
};

// "Off by 23.40", whichever way it's off
export const offBy = (difference: number): string => `Off by ${amount(Math.abs(difference), 2)}`;

// The account page's status in words: "Matches the bank on 3 Dec", "Off by 23.40 since 3 Dec", or nothing to add
export const statusText = (status: AccountStatus | null | undefined, today = new Date()): string | null => {
    if (!status?.day) return null;
    if (status.state === 'matches') return `Matches the bank on ${dayLabel(status.day, today)}`;
    if (status.state === 'off' && status.difference !== null) return `${offBy(status.difference)} since ${dayLabel(status.day, today)}`;

    return null;
};

// What a check row says about the app's balance before it: "Matches", "Off by 23.40", "Marked right", or nothing to compare
export const checkStateText = (state: CheckState | null | undefined, difference: number | null | undefined): string | null => {
    if (state === 'matches') return 'Matches';
    if (state === 'accepted') return 'Marked right';
    if (state === 'off' && difference !== null && difference !== undefined) return offBy(difference);

    return null;
};

// A due date is at most 5 days off, so it never needs its year: "5 Jan"
const dueDayLabel = (on: string): string => format(dayOf(on), 'd MMM');

// A card's payment due soon: "2,960.00 due 5 Jan"
export const dueLine = (due: AccountDue): string => `${amount(due.amount, 2)} due ${dueDayLabel(due.on)}`;

// "2,960.00 by 5 Jan"
export const dueBy = (due: AccountDue): string => `${amount(due.amount, 2)} by ${dueDayLabel(due.on)}`;

// "due in 4 days", "due tomorrow", "due today"
export const dueIn = (on: string, today = new Date()): string => {
    const days = differenceInCalendarDays(dayOf(on), startOfDay(today));

    if (days <= 0) return 'due today';
    if (days === 1) return 'due tomorrow';

    return `due in ${days} days`;
};

// Needs you's Review: the account's page at the check that's off
export const checkHref = (accountId: number, checkId: number): string => `/accounts/${accountId}?check=${checkId}`;

// The check an account page was opened at (checkHref's ?check=), if any
export const checkFromSearch = (search: string): number | null => {
    const id = Number(new URLSearchParams(search).get('check'));

    return Number.isInteger(id) && id > 0 ? id : null;
};

const SOURCES: Record<CheckSource, string> = { typed: 'Typed', sms: 'From an SMS', statement: 'From a statement', ai: 'From an AI app' };

export const checkSource = (source: CheckSource): string => SOURCES[source] ?? 'Typed';

// "1 earlier transaction" / "1,732 earlier transactions"
export const countOf = (count: number, one: string, many: string): string => `${amount(count)} ${count === 1 ? one : many}`;

// What deleting an account does, for its confirmation. Without counts from the server it says it without numbers.
export const deleteSummary = (counts?: { transactions: number; checks: number }): string => {
    if (!counts) return 'Its transactions will lose their account and stay in Transactions. Its balance checks go.';

    const parts: string[] = [];
    if (counts.transactions === 1) parts.push('1 transaction will lose its account and stay in Transactions.');
    if (counts.transactions > 1) parts.push(`${amount(counts.transactions)} transactions will lose their account and stay in Transactions.`);
    if (counts.checks === 1) parts.push('Its balance check goes.');
    if (counts.checks > 1) parts.push(`Its ${amount(counts.checks)} balance checks go.`);

    return parts.length > 0 ? parts.join(' ') : 'Nothing else changes.';
};
