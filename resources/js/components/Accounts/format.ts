import { format, getDaysInMonth, isSameYear, parseISO, startOfDay } from 'date-fns';

import { amount } from '@/components/Wallet/format';
import type { Account, CheckSource } from './types';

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

// The line under an account's name on the Accounts page
export const accountLine = (
    account: Pick<Account, 'kind' | 'numbers' | 'due_day' | 'closed_on' | 'exclude_from_totals'>,
    today = new Date(),
): string => {
    const parts: string[] = [];
    const digits = lastDigits(account.numbers);

    if (account.closed_on) {
        parts.push(`Closed ${dayLabel(account.closed_on, today)}`);
    } else if ((account.kind === 'credit_card' || account.kind === 'loan') && account.due_day) {
        parts.push(dueLabel(account.due_day, today));
    } else if (digits) {
        parts.push(digits);
    }

    if (account.exclude_from_totals) parts.push('Not in net worth');

    return parts.join(' · ');
};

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
