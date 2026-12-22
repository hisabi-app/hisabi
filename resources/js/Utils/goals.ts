import { format, parseISO } from 'date-fns';

import { amount, toAmount } from '@/components/Wallet/format';
import type { AccountKind } from '@/components/Accounts/types';
import type { Transaction } from '@/components/Home/types';

export type GoalStatus = 'reached' | 'on_track' | 'behind' | 'ended';

export interface GoalCategory {
    id: number;
    name: string;
    type: string;
    color: string | null;
    icon: string | null;
}

export interface GoalAccount {
    id: number;
    name: string;
    kind: AccountKind;
}

export interface Goal {
    id: number;
    name: string;
    amount: number;
    starts_on: string;
    // The goal's last day, which counts in full
    due_on: string;
    // What its categories (or accounts) hold now, all time, including what was there before it started
    progress: number;
    start_balance: number;
    // Where a steady pace would have it by now
    expected: number;
    status: GoalStatus;
    behind_by: number;
    short_by: number;
    color: string | null;
    icon: string | null;
    // A goal adds up categories or accounts, never both; accounts is missing from older servers
    categories: GoalCategory[];
    accounts?: GoalAccount[];
}

export interface GoalDetail {
    goal: Goal;
    // The categories' total at the end of each day from `from` on
    running: { from: string; totals: number[] };
    transactions: Transaction[];
}

export const tracksAccounts = (goal: Pick<Goal, 'accounts'>): boolean => (goal.accounts?.length ?? 0) > 0;

// What a goal adds up, by name: "Rainy day, Index fund" or "Savings"
export const goalSources = (goal: Pick<Goal, 'categories' | 'accounts'>): string =>
    (tracksAccounts(goal) ? (goal.accounts ?? []) : goal.categories).map((source) => source.name).join(', ');

// Bars and rings: how much of the amount is there, 0 to 100
export const goalPercentage = (goal: Pick<Goal, 'amount' | 'progress'>) => {
    const total = toAmount(goal.amount);

    return total > 0 ? Math.max(0, Math.min(100, (toAmount(goal.progress) / total) * 100)) : 0;
};

// Where the "today" tick sits on the bar: where a steady pace would have it
export const pacePercentage = (goal: Pick<Goal, 'amount' | 'expected'>) => {
    const total = toAmount(goal.amount);

    return total > 0 ? Math.max(0, Math.min(100, (toAmount(goal.expected) / total) * 100)) : 0;
};

// "On track", "Behind by 900", "Reached", "Ended 1,800 short": status in words, never by colour alone
export const goalStatusText = (goal: Pick<Goal, 'status' | 'behind_by' | 'short_by'>) => {
    switch (goal.status) {
        case 'reached':
            return 'Reached';
        case 'behind':
            return `Behind by ${amount(goal.behind_by)}`;
        case 'ended':
            return `Ended ${amount(goal.short_by)} short`;
        default:
            return 'On track';
    }
};

export const goalStatusClass = (status: GoalStatus) =>
    status === 'behind' ? 'font-semibold text-warning' : status === 'reached' ? 'font-semibold text-success' : 'text-muted-foreground';

// "by 31 Mar", with the year when it isn't this one
export const dueLabel = (dueOn: string, today = new Date()) => {
    const due = parseISO(dueOn);

    return `by ${format(due, due.getFullYear() === today.getFullYear() ? 'd MMM' : 'd MMM yyyy')}`;
};
