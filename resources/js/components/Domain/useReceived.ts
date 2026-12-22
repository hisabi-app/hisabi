import { useState } from 'react';

import { mainCurrency } from '@/components/Wallet/format';
import { currencyPair, needsReceived, receivedAt, shownReceived, type ReceivedEdit } from './addByHand';

interface Rated {
    id: number;
    currency?: string;
    rate?: number | null;
}

/**
 * A transfer's "Received", asked only when From and To are in different currencies: it starts at the amount at today's
 * rates (to the cent) and follows it until typed; what's typed stays while the money goes between the same two currencies.
 * `start` is a saved transfer's received amount, kept as typed.
 */
export function useReceived(accounts: Rated[], fromId: number | null | undefined, toId: number | null | undefined, amount: string, start?: string) {
    const main = mainCurrency();
    const pair = currencyPair(accounts, fromId, toId, main);
    const [edit, setEdit] = useState<ReceivedEdit | null>(() => (start !== undefined ? { pair, value: start } : null));
    const ask = needsReceived(accounts, fromId, toId, main);
    const prefill = ask ? receivedAt(amount, accounts, fromId, toId, main) : '';
    const typed = edit !== null && edit.pair === pair;

    return {
        ask,
        value: ask ? shownReceived(edit, pair, prefill) : '',
        // Still today's rate's figure, not one typed
        atRate: ask && !typed && prefill !== '',
        set: (value: string) => setEdit({ pair, value }),
        reset: () => setEdit(null),
    };
}
