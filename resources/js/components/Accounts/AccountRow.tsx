import { Link } from '@inertiajs/react';

import { isForeign, mainCurrency } from '@/components/Wallet/format';
import { cn } from '@/lib/utils';
import { accountHref, accountLead, accountLine, mainValueLine, signedAmount } from './format';
import KindTile from './KindTile';
import type { Account } from './types';

// One account on the Accounts page: its kind, name, a line of what to know, and its balance (what's owed for debts).
// One in another currency shows its own amount with its code, and what that is in the app's currency muted under it.
// The whole row opens the account, at the check that's off when the bank disagrees.
export default function AccountRow({ account, today }: { account: Account; today?: Date }) {
    const line = accountLine(account, today);
    const lead = accountLead(account, today);
    const main = mainCurrency();
    const foreign = isForeign(account.currency, main);
    const inMain = mainValueLine(account, main);
    const twoRows = Boolean(line) || foreign;

    // The divider between rows sits on this plain wrapper, so the row's rounded hover never bends it
    return (
        <div>
            <Link
                href={accountHref(account)}
                className="-mx-2 grid grid-cols-[36px_minmax(0,1fr)_auto] items-center gap-x-3 rounded-xl px-2 py-2.5 transition-colors duration-150 hover:bg-secondary/60 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
            >
                <KindTile kind={account.kind} className={cn(twoRows && 'row-span-2')} />
                <p className={cn('truncate font-semibold', twoRows && !line && 'row-span-2')}>{account.name}</p>
                {line && (
                    <p className="col-start-2 truncate text-[12.5px] text-muted-foreground">
                        {lead && <span className={cn(lead.warning && 'font-semibold text-warning tabular')}>{lead.text}</span>}
                        {lead && account.exclude_from_totals && ' · '}
                        {account.exclude_from_totals && <span>Not in net worth</span>}
                    </p>
                )}
                <p
                    className={cn(
                        'col-start-3 row-start-1 text-right text-sm font-semibold font-rounded tabular',
                        twoRows && !foreign && 'row-span-2',
                    )}
                >
                    {foreign && <small className="mr-1 text-[11px] font-semibold text-muted-foreground">{account.currency}</small>}
                    {signedAmount(account.shown, 2)}
                </p>
                {inMain && <p className="col-start-3 row-start-2 text-right text-[12px] text-muted-foreground font-rounded tabular">{inMain}</p>}
            </Link>
        </div>
    );
}
