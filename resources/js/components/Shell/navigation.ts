import {
    BankIcon,
    ChartLineUpIcon,
    GearSixIcon,
    HouseIcon,
    ReceiptIcon,
    StorefrontIcon,
    TagIcon,
    WalletIcon,
    type Icon,
} from '@phosphor-icons/react';

import type { AccountGroupKey, AccountKind } from '@/components/Accounts/types';

// An open account in the sidebar
export interface NavAccount {
    id: number;
    name: string;
    kind: AccountKind;
    group: AccountGroupKey;
    // Held for assets, owed (positive) for debts, in its own currency
    shown: number;
    is_debt: boolean;
    // Something to look at on its page (a gap, a card due soon)
    attention: boolean;
    // Its currency; missing from older servers, which means the app's
    currency?: string;
    // Today's rate (one unit in the app's currency) and shown at it; null with no rate at all, missing from older servers
    rate?: number | null;
    balance_main?: number | null;
}

export interface Navigation {
    // new: no transactions yet; early: less than a month of them; full: everything unlocked
    stage: 'new' | 'early' | 'full';
    has_budgets: boolean;
    counts: { budgets: number; brands: number };
    // Open accounts in the Accounts page's order; missing from older servers
    accounts?: NavAccount[];
    // What they add up to, the Accounts page's net worth, in the app's currency; missing from older servers
    net_worth?: number | null;
    // The account last picked in Add by hand, while it's still open
    last_account_id?: number | null;
}

export interface NavItem {
    key: string;
    label: string;
    href: string;
    // Ziggy route name, used to tell which item is current
    route: string;
    icon: Icon;
    count?: keyof Navigation['counts'];
    visible?: (nav: Navigation) => boolean;
}

export const MAIN_ITEMS: NavItem[] = [
    { key: 'home', label: 'Home', href: '/', route: 'home', icon: HouseIcon },
    { key: 'transactions', label: 'Transactions', href: '/transactions', route: 'transactions', icon: ReceiptIcon },
    // Budgets appear with the first transactions, Insights once there's a month to look back on
    {
        key: 'budgets',
        label: 'Budgets',
        href: '/budgets',
        route: 'budgets',
        icon: WalletIcon,
        count: 'budgets',
        visible: (nav) => nav.stage !== 'new' || nav.has_budgets,
    },
    { key: 'insights', label: 'Insights', href: '/insights', route: 'insights', icon: ChartLineUpIcon, visible: (nav) => nav.stage === 'full' },
];

// Phones reach the Accounts page from the dock's More sheet; on laptops it's the sidebar's Accounts item, with the list on hover
export const ACCOUNTS_ITEM: NavItem = { key: 'accounts', label: 'Accounts', href: '/accounts', route: 'accounts', icon: BankIcon };

export const MANAGE_ITEMS: NavItem[] = [
    { key: 'brands', label: 'Brands', href: '/brands', route: 'brands', icon: StorefrontIcon, count: 'brands' },
    { key: 'categories', label: 'Categories', href: '/categories', route: 'categories', icon: TagIcon },
    { key: 'settings', label: 'Settings', href: '/settings', route: 'settings', icon: GearSixIcon },
];

export const FALLBACK_NAV: Navigation = { stage: 'full', has_budgets: true, counts: { budgets: 0, brands: 0 } };

export const isVisible = (item: NavItem, nav: Navigation) => (item.visible ? item.visible(nav) : true);

// Ziggy's global route() helper, injected by @routes
type ZiggyRoute = () => { current: (name: string) => boolean };

export const isCurrent = (item: NavItem) => {
    try {
        return Boolean(((window as any).route as ZiggyRoute)().current(item.route));
    } catch {
        return false;
    }
};

// A newly unlocked section gets a dot until it's opened once (per browser)
const seenKey = (key: string) => `hisabi.seen.${key}`;

export const hasSeen = (key: string): boolean => {
    try {
        return window.localStorage.getItem(seenKey(key)) === '1';
    } catch {
        return true;
    }
};

export const markSeen = (key: string) => {
    try {
        window.localStorage.setItem(seenKey(key), '1');
    } catch {
        // Storage can be unavailable (private mode); the dot just stays
    }
};
