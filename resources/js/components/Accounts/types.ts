import type { Transaction } from '@/components/Home/types';

export type AccountKind = 'current' | 'savings' | 'cash' | 'credit_card' | 'investment' | 'property' | 'other' | 'loan';

export type AccountGroupKey = 'cash' | 'cards' | 'investments' | 'property' | 'other' | 'loans';

// What a transaction says about its account, and what an account picker lists
export interface AccountSummary {
    id: number;
    name: string;
    kind: AccountKind;
    // Missing where the server doesn't send it, which means the app's
    currency?: string;
}

export interface Account {
    id: number;
    name: string;
    kind: AccountKind;
    group: AccountGroupKey;
    currency: string;
    // Card and account numbers as they appear in SMS (3 to 6 digits)
    numbers: string[];
    // Credit cards and loans
    is_debt: boolean;
    // Investments, property, other assets and loans: their checks are valuations
    valued_by_hand: boolean;
    // What it adds to net worth (debts negative)
    balance: number;
    // What the screen shows: held for assets, owed (positive) for debts, in the account's own currency
    shown: number;
    // shown in the app's currency at today's rate (the same as shown for an account in it); null with no rate at all.
    // Both missing from older servers.
    balance_main?: number | null;
    // Today's rate: one unit of its currency in the app's (1 for the app's own); null with none
    rate?: number | null;
    credit_limit: number | null;
    available: number | null;
    statement_day: number | null;
    due_day: number | null;
    exclude_from_totals: boolean;
    closed_on: string | null;
    position: number;
    has_checks: boolean;
    // The Accounts page only (missing elsewhere and from older servers): the latest gap not marked right, and a card due soon
    off_by?: AccountOffBy | null;
    due?: AccountDue | null;
}

// An account the bank disagrees with: bank − app (shown units), the check's day and id
export interface AccountOffBy {
    difference: number;
    day: string;
    check_id: number;
}

export interface AccountGroup {
    key: AccountGroupKey;
    label: string;
    // In shown units: cards and loans are what's owed
    total: number;
    accounts: Account[];
}

// A rate typed by hand in Settings: one unit of the currency in the app's, on that day
export interface TypedRate {
    currency: string;
    rate: number;
    day: string;
}

// GET /api/v1/currencies
export interface Currencies {
    main: string;
    // What an account can be in: the app's own first
    options: string[];
    typed: TypedRate[];
}

export interface AccountsIndex {
    currency: string;
    net_worth: number;
    groups: AccountGroup[];
    closed: Account[];
}

export interface BalancePoint {
    date: string;
    value: number;
}

export type CheckSource = 'typed' | 'sms' | 'statement' | 'ai';

export interface BalanceCheck {
    id: number;
    at: string;
    balance: number;
    source: CheckSource;
}

// How the account's latest check day compares with the app: "matches", "off" (the latest gap not marked right,
// with its day and bank − app), or "none" without checks (or for kinds that aren't compared)
export interface AccountStatus {
    state: 'matches' | 'off' | 'none';
    day: string | null;
    difference: number | null;
    // The off check's id, which Review scrolls to (missing from an older server: it finds the day's check that's off)
    check_id?: number | null;
}

// A card's payment that's due within 5 days: what's left of the statement's amount, and the day
export interface AccountDue {
    amount: number;
    on: string;
}

export interface AccountDetail {
    account: Account;
    last_check: BalanceCheck | null;
    // Not in the PR 1 contract: what a delete would touch, used by the confirmation when the server sends it
    counts?: { transactions: number; checks: number };
    // Both missing from older servers
    status?: AccountStatus;
    due?: AccountDue | null;
}

export interface PastTransactions {
    // Transactions without an account whose SMS name these numbers
    count: number;
    // Ones already on another account, which stay there
    elsewhere: number;
}

export interface SavedAccount {
    account: Account;
    past: PastTransactions;
}

// A transfer leg carries its transfer, as in lists
export type ActivityTransaction = Pick<Transaction, 'id' | 'amount' | 'note' | 'created_at' | 'brand' | 'transfer'> & { direction: 'in' | 'out' };

// A check against the app's balance before it: "matches", "off" (a gap), or "accepted" (marked right).
// null for a check with nothing before it to compare.
export type CheckState = 'matches' | 'off' | 'accepted';

export type ActivityItem =
    | { type: 'transaction'; key: string; at: string; balance_after: number; transaction: ActivityTransaction }
    | {
          type: 'check';
          key: string;
          at: string;
          id: number;
          balance: number;
          source: CheckSource;
          // Both missing from older servers; difference is bank − app, in shown units
          state?: CheckState | null;
          difference?: number | null;
      };

export interface ActivityPage {
    items: ActivityItem[];
    next: string | null;
}

export type NetWorthPeriod = '1y' | 'all';

export type SeriesPeriod = '1m' | '6m' | '1y' | 'all';

export interface AccountInput {
    name: string;
    kind: AccountKind;
    // Refused (422 on currency) once the account has transactions
    currency?: string;
    numbers?: string[];
    credit_limit?: number | null;
    statement_day?: number | null;
    due_day?: number | null;
    exclude_from_totals?: boolean;
    // New accounts only, in shown units (owed for debts): the starting balance check
    balance?: number;
    on?: string;
}

// The other side of a Savings or Investment brand's transactions moved onto an account: left waiting (Needs you asks
// about each), an account the owner doesn't track (one-sided), or one of their accounts, by id
export type MoveOther = 'waiting' | 'untracked' | number;

// A goal over the brand's category: "account" once the move leaves the category holding nothing of its own (it
// switches to tracking the account instead, carrying its progress over); "less" when another category, or another
// brand in this one, still holds money (it stays over categories, counting less)
export interface MoveBrandGoal {
    id: number;
    name: string;
    becomes: 'account' | 'less';
}

// What a move would do, in the app's currency
export interface MoveBrandPreview {
    count: number;
    // Money put into the account (the brand's positive amounts) and taken out of it
    into: { count: number; total: number };
    out_of: { count: number; total: number };
    earliest: string | null;
    latest: string | null;
    // Ones on another account already: that account becomes their other side, whatever's picked
    already_on_accounts: number;
    goals: MoveBrandGoal[];
}
