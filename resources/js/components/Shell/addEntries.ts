import { ArrowsLeftRightIcon, ChatCircleTextIcon, PencilSimpleIcon, type Icon } from '@phosphor-icons/react';

import { canTransfer } from '@/components/Domain/addByHand';
import type { AddRequest } from '@/hooks/useDataChanged';

export interface AddEntry {
    key: 'sms' | 'manual' | 'transfer';
    label: string;
    icon: Icon;
    request: AddRequest;
}

// The Add menu, on the floating + and the dock's: Transfer once there are two open accounts to move between.
// On an account's own page, Add by hand and Transfer start on it.
export function addEntries(accounts: unknown[], accountId?: number | null): AddEntry[] {
    const onAccount = accountId != null ? { accountId } : {};
    const entries: AddEntry[] = [
        { key: 'sms', label: 'Paste a bank SMS', icon: ChatCircleTextIcon, request: { kind: 'sms' } },
        { key: 'manual', label: 'Add by hand', icon: PencilSimpleIcon, request: { kind: 'manual', ...onAccount } },
    ];

    return canTransfer(accounts)
        ? [...entries, { key: 'transfer', label: 'Transfer', icon: ArrowsLeftRightIcon, request: { kind: 'manual', mode: 'transfer', ...onAccount } }]
        : entries;
}
