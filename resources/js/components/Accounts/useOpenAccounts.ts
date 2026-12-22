import { usePage } from '@inertiajs/react';

import type { Navigation, NavAccount } from '@/components/Shell/navigation';

// The open accounts every page gets with the sidebar, and the one Add by hand last used
export function useOpenAccounts(): { accounts: NavAccount[]; lastAccountId: number | null } {
    const nav = usePage<{ nav?: Navigation | null }>().props.nav;

    return { accounts: nav?.accounts ?? [], lastAccountId: nav?.last_account_id ?? null };
}
