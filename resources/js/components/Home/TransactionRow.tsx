import { Link } from '@inertiajs/react';

import { isLeg, legDirection, settleQuestion, transferAmount, transferTitle } from '@/components/Transfers/format';
import TransferTile from '@/components/Transfers/TransferTile';
import type { TransferLeg } from '@/components/Transfers/types';
import Tile from '@/components/Wallet/Tile';
import { cn } from '@/lib/utils';
import { isMoneyIn, rowAmount, rowCurrency, rowLine } from '@/Utils/transactions';
import { shortDate } from './dates';
import type { Transaction } from './types';

interface TransactionRowProps {
    transaction: Transaction;
    // Shown under the brand instead of the category, e.g. inside a category's own detail
    hideCategory?: boolean;
    onChooseCategory?: () => void;
    // Opens a transfer (or, for a leg still waiting, where it went); without it a transfer's row is plain
    onOpenTransfer?: (leg: TransferLeg) => void;
}

const grid = 'grid grid-cols-[36px_minmax(0,1fr)_auto] items-center gap-x-3 py-2.5';

// An amount in another currency than the app's says which, as a small muted prefix
export function CurrencyCode({ code }: { code: string | null }) {
    return code ? <small className="mr-1 text-[11px] font-semibold text-muted-foreground">{code}</small> : null;
}

// One row for the whole transfer: grey arrows, "Everyday → Travel card", "Card payment · 1 Dec", and the amount muted with
// no sign (money moved, nothing spent). A leg still waiting for its other side asks where it went.
function TransferRow({ leg, onOpen }: { leg: TransferLeg; onOpen?: (leg: TransferLeg) => void }) {
    const waiting = leg.transfer.waiting;
    const question = waiting ? settleQuestion(legDirection(leg)) : null;
    const rest = rowLine(waiting ? null : leg.transfer.label, shortDate(leg.created_at));
    const content = (
        <>
            <TransferTile className="row-span-2" />
            <span className="block truncate font-semibold">{transferTitle(leg)}</span>
            <span className="col-start-2 block truncate text-[12.5px] text-muted-foreground">
                {question && <span className={cn('font-semibold', onOpen ? 'text-info' : 'text-foreground')}>{question}</span>}
                {question ? ` · ${rest}` : rest}
            </span>
            <span className="col-start-3 row-span-2 row-start-1 block text-right text-sm font-semibold text-muted-foreground font-rounded tabular">
                <CurrencyCode code={rowCurrency(leg)} />
                {transferAmount(leg)}
            </span>
        </>
    );

    if (!onOpen) return <div className={grid}>{content}</div>;

    // The divider between rows sits on this plain wrapper, so the row's rounded hover never bends it
    return (
        <div>
            <button
                type="button"
                onClick={() => onOpen(leg)}
                className={cn(
                    grid,
                    '-mx-2 w-[calc(100%+1rem)] rounded-xl px-2 text-left transition-colors duration-150 hover:bg-secondary/60 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none',
                )}
            >
                {content}
            </button>
        </div>
    );
}

// "Groceries · Everyday · 3 Dec": the category (or the link that asks for one), the account it's on, and the day
export default function TransactionRow({ transaction, hideCategory, onChooseCategory, onOpenTransfer }: TransactionRowProps) {
    if (isLeg(transaction)) return <TransferRow leg={transaction} onOpen={onOpenTransfer} />;

    const category = transaction.brand.category;
    const moneyIn = isMoneyIn(transaction);
    const rest = rowLine(transaction.account?.name, shortDate(transaction.created_at));

    let lead: React.ReactNode = null;
    if (transaction.brand.id === null && !hideCategory) {
        // Its brand was deleted: the Transactions page lists these to pick one
        lead = (
            <Link href="/transactions?brand=none" className="font-semibold text-info hover:underline">
                Choose a brand
            </Link>
        );
    } else if (!hideCategory && category) {
        lead = category.name;
    } else if (!hideCategory && onChooseCategory) {
        lead = (
            <button type="button" onClick={onChooseCategory} className="font-semibold text-info hover:underline">
                Choose a category
            </button>
        );
    }

    return (
        <div className={grid}>
            <Tile color={category?.color} icon={category?.icon} className="row-span-2" label={category?.name ?? 'No category'} />
            <p className="truncate font-semibold">{transaction.brand.name}</p>
            <p className="col-start-2 truncate text-[12.5px] text-muted-foreground">
                {lead}
                {lead ? ` · ${rest}` : rest}
            </p>
            <p className={cn('col-start-3 row-span-2 row-start-1 text-right text-sm font-semibold font-rounded tabular', moneyIn && 'text-success')}>
                <CurrencyCode code={rowCurrency(transaction)} />
                {rowAmount(transaction)}
            </p>
        </div>
    );
}
