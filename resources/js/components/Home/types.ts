import type { AccountSummary } from '@/components/Accounts/types';
import type { TransferInfo, TransferPair } from '@/components/Transfers/types';
import type { Goal } from '@/Utils/goals';
import type { BudgetStatus } from '@/Utils/budgets';

export type Stage = 'new' | 'early' | 'full';

export interface CategorySummary {
    id: number;
    name: string;
    color: string | null;
    icon: string | null;
}

export interface UncategorizedBrand {
    id: number;
    name: string;
    transactions: number;
    total: number;
}

export interface AttentionBudget {
    id: number;
    name: string;
    spent: number;
    amount: number;
    status: BudgetStatus;
}

export interface Budget {
    id: number;
    name: string;
    amount: number | string;
    reoccurrence: string;
    total_transactions_amount: number | string;
    elapsed_days_percentage: number;
    start_at_date: string;
    end_at_date: string;
    status: BudgetStatus;
    is_saving: boolean;
    color: string | null;
    icon: string | null;
}

// Did money leave the account (out) or arrive (in)? The bank's fact, whatever the brand's category
export type Direction = 'out' | 'in';

export interface Transaction {
    id: number;
    amount: number | string;
    note: string | null;
    created_at: string;
    // id is null when the brand was deleted; name is then "No brand"
    brand: {
        id: number | null;
        name: string;
        category: (CategorySummary & { type: string }) | null;
    };
    // Missing from older servers and from lists that don't send it
    direction?: Direction;
    // null without one; missing where the server doesn't send it (a budget's detail)
    account?: AccountSummary | null;
    // A transfer leg's transfer; null on a standard transaction, missing from older servers
    transfer?: TransferInfo | null;
}

// A card or account number SMS name that no account has yet
export interface NewNumber {
    number: string;
    // Transactions without an account whose SMS name it
    transactions: number;
    // The latest one's brand and day
    brand: string | null;
    created_at: string;
}

// An account whose latest check disagrees with the app (the latest gap not marked right, in the last 60 days).
// bank and app are in shown units (owed for debts); difference is bank − app.
export interface OffBy {
    account: AccountSummary;
    check_id: number;
    day: string;
    bank: number;
    app: number;
    difference: number;
}

// A card payment due within 5 days: what's left of the statement's amount, and the day
export interface DueSoon {
    account: AccountSummary;
    amount: number;
    on: string;
}

// A currency an account is in that has no rate at all, so its accounts aren't in net worth until one is typed
export interface NoRate {
    currency: string;
}

export type Insight =
    | { kind: 'top_brand'; brand: { id: number; name: string }; category: CategorySummary | null; total: number; count: number }
    | { kind: 'category_up'; category: CategorySummary | null; difference: number; total: number }
    | {
          kind: 'saved';
          category: CategorySummary | null;
          // The savings account the latest saving moved into, when it was a transfer (category null then); missing from older servers
          account?: { id: number; name: string } | null;
          total: number;
          last_at: string | null;
      };

export interface HomeData {
    stage: Stage;
    needs_you: {
        brands: { count: number; items: UncategorizedBrand[] };
        budgets: AttentionBudget[];
        unparsed_sms: number;
        no_brand: number;
        // Both only once an open account exists; missing from older servers
        new_numbers?: { count: number; items: NewNumber[] };
        no_account?: number;
        // Pairs that look like one transfer, and legs still waiting for their other side; missing from older servers
        transfers?: { count: number; items: TransferPair[] };
        waiting_legs?: { count: number; items: Transaction[] };
        // Cards due within 5 days, and accounts the bank disagrees with; missing from older servers
        due_soon?: { count: number; items: DueSoon[] };
        off_by?: { count: number; items: OffBy[] };
        // Currencies accounts are in with no rate at all, left out of net worth; missing from older servers
        no_rate?: { count: number; items: NoRate[] };
    };
    month: {
        spent: number;
        spent_last_month_to_date: number;
        has_last_month: boolean;
        started_at: string | null;
        daily: number[];
        last_month_daily: number[];
    };
    insights: Insight[];
    budgets: Budget[];
    goals: Goal[];
    recent: Transaction[];
    suggestion: { category: CategorySummary | null; spent: number } | null;
}

export type Detail = { kind: 'budget'; id: number } | { kind: 'goal'; id: number } | { kind: 'brands' } | null;
