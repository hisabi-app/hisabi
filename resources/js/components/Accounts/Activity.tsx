import { useCallback, useEffect, useRef, useState } from 'react';
import { CheckIcon, XIcon } from '@phosphor-icons/react';

import { isLeg, legAmount, legDirection, legTitle, settleQuestion } from '@/components/Transfers/format';
import TransferTile from '@/components/Transfers/TransferTile';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import EmptyState from '@/components/Wallet/EmptyState';
import Panel from '@/components/Wallet/Panel';
import Tile from '@/components/Wallet/Tile';
import { amount, toAmount } from '@/components/Wallet/format';
import { deleteBalanceCheck, getAccountActivity } from '@/Api/accounts';
import { cn } from '@/lib/utils';
import { checkSource, dayLabel, signedAmount } from './format';
import type { ActivityItem, ActivityPage, ActivityTransaction } from './types';

type CheckItem = Extract<ActivityItem, { type: 'check' }>;
type TransactionItem = Extract<ActivityItem, { type: 'transaction' }>;

interface ActivityProps {
    accountId: number;
    // Bumped when something changed, so the list starts again from the newest
    version: number;
    isDebt: boolean;
    index: number;
    // Opens the usual transaction edit; rows aren't buttons without it
    onOpenTransaction?: (transaction: ActivityTransaction) => void;
    // Opens a transfer leg's transfer (or, while it waits, where it went); a leg's row isn't a button without it
    onOpenTransfer?: (transaction: ActivityTransaction) => void;
    // After a typed balance is removed; without it there's no remove button
    onCheckRemoved?: () => void;
}

// A transfer leg, from this account's side: "To Rainy day", "Payment from Everyday", with the transfer's label and the day under it.
// One still waiting for its other side asks where it went.
function legParts(transaction: ActivityTransaction & { transfer: NonNullable<ActivityTransaction['transfer']> }, interactive: boolean) {
    const waiting = transaction.transfer.waiting;
    const question = waiting ? settleQuestion(legDirection(transaction)) : null;
    const rest = [waiting ? null : transaction.transfer.label, dayLabel(transaction.created_at), transaction.note].filter(Boolean).join(' · ');

    return {
        tile: <TransferTile className="row-span-2" />,
        title: legTitle(transaction),
        line: (
            <>
                {question && <span className={cn('font-semibold', interactive ? 'text-info' : 'text-foreground')}>{question}</span>}
                {question ? ` · ${rest}` : rest}
            </>
        ),
        amount: legAmount(transaction),
    };
}

function TransactionRow({ item, isDebt, onOpen }: { item: TransactionItem; isDebt: boolean; onOpen?: (transaction: ActivityTransaction) => void }) {
    const { transaction } = item;
    const category = transaction.brand.category;
    const incoming = transaction.direction === 'in';
    const value = toAmount(transaction.amount);
    const leg = isLeg(transaction) ? legParts(transaction, Boolean(onOpen)) : null;
    const line = leg ? leg.line : [category?.name, dayLabel(transaction.created_at), transaction.note].filter(Boolean).join(' · ');
    const content = (
        <>
            {leg ? leg.tile : <Tile color={category?.color} icon={category?.icon} className="row-span-2" label={category?.name ?? 'No category'} />}
            <span className="block truncate font-semibold">{leg ? leg.title : transaction.brand.name}</span>
            <span className="col-start-2 block truncate text-[12.5px] text-muted-foreground">{line}</span>
            <span className={cn('col-start-3 row-start-1 block text-right text-sm font-semibold font-rounded tabular', incoming && 'text-success')}>
                {leg ? (
                    leg.amount
                ) : (
                    <>
                        {incoming && value >= 0 ? '+' : ''}
                        {amount(value, 2)}
                    </>
                )}
            </span>
            <span className="col-start-3 row-start-2 block text-right text-[11.5px] text-muted-foreground font-rounded tabular">
                <span className="sr-only">{isDebt ? 'Owed after: ' : 'Balance after: '}</span>
                {signedAmount(item.balance_after, 2)}
            </span>
        </>
    );
    const grid = 'grid grid-cols-[36px_minmax(0,1fr)_auto] items-center gap-x-3 py-2.5';

    if (!onOpen) return <div className={grid}>{content}</div>;

    // The divider between rows sits on this plain wrapper, so the row's rounded hover never bends it
    return (
        <div>
            <button
                type="button"
                onClick={() => onOpen(transaction)}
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

// A balance the bank gave (typed in for now): a quiet row between the transactions.
// A typed one can be removed with no confirmation: it's as easy to type again.
function CheckRow({ item, onRemoved }: { item: CheckItem; onRemoved?: () => void }) {
    const [removing, setRemoving] = useState(false);
    const [failed, setFailed] = useState(false);
    const removable = item.source === 'typed' && onRemoved;
    const balance = signedAmount(item.balance, 2);

    const remove = () => {
        if (!onRemoved || removing) return;

        setRemoving(true);
        setFailed(false);
        deleteBalanceCheck(item.id)
            .then(onRemoved)
            .catch(() => {
                setFailed(true);
                setRemoving(false);
            });
    };

    return (
        <div
            className={cn(
                'grid items-center gap-x-3 py-2.5',
                removable ? 'grid-cols-[36px_minmax(0,1fr)_auto]' : 'grid-cols-[36px_minmax(0,1fr)]',
                removing && 'opacity-50',
            )}
        >
            <span
                className="row-span-2 grid size-9 place-items-center rounded-[10px] bg-card text-foreground ring-[1.5px] ring-foreground ring-inset"
                aria-hidden="true"
            >
                <CheckIcon size={16} weight="bold" />
            </span>
            <span className="block truncate text-[13.5px] font-medium text-muted-foreground">
                Balance checked · <span className="font-rounded tabular">{balance}</span>
            </span>
            <span className={cn('col-start-2 block truncate text-[12.5px]', failed ? 'text-destructive' : 'text-muted-foreground')}>
                {failed ? 'Couldn’t remove it. Try again.' : dayLabel(item.at)}
                {!failed && item.source !== 'typed' && ` · ${checkSource(item.source)}`}
            </span>
            {removable && (
                <button
                    type="button"
                    onClick={remove}
                    disabled={removing}
                    className="col-start-3 row-span-2 row-start-1 grid size-8 place-items-center rounded-full text-muted-foreground transition-colors duration-150 hover:bg-secondary hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                    aria-label={`Remove the balance of ${balance} on ${dayLabel(item.at)}`}
                >
                    <XIcon size={14} weight="bold" aria-hidden="true" />
                </button>
            )}
        </div>
    );
}

function RowsSkeleton({ rows = 4 }: { rows?: number }) {
    return (
        <div className="grid gap-3 py-2" aria-busy="true" aria-label="Loading">
            {Array.from({ length: rows }, (_, i) => (
                <Skeleton key={i} className="h-9 w-full" />
            ))}
        </div>
    );
}

// Everything on the account, newest first, with the balance after each transaction; the next page loads as the end comes into view
export default function Activity({ accountId, version, isDebt, index, onOpenTransaction, onOpenTransfer, onCheckRemoved }: ActivityProps) {
    const [items, setItems] = useState<ActivityItem[] | null>(null);
    const [next, setNext] = useState<string | null>(null);
    const [error, setError] = useState(false);
    const [moreError, setMoreError] = useState(false);
    const [loadingMore, setLoadingMore] = useState(false);
    const [sentinel, setSentinel] = useState<HTMLDivElement | null>(null);
    // A reload starts a new generation; pages still on their way from the last one are dropped
    const generation = useRef(0);
    const loading = useRef(false);

    const loadFirst = useCallback(() => {
        const current = ++generation.current;
        loading.current = false;
        setLoadingMore(false);
        setError(false);
        setMoreError(false);

        getAccountActivity(accountId)
            .then((page: ActivityPage) => {
                if (current !== generation.current) return;
                setItems(page.items);
                setNext(page.next);
            })
            .catch(() => current === generation.current && setError(true));
    }, [accountId]);

    // version is only a trigger: a change elsewhere reloads from the newest
    // eslint-disable-next-line react-hooks/exhaustive-deps
    useEffect(loadFirst, [loadFirst, version]);

    const loadMore = useCallback(() => {
        if (!next || loading.current) return;

        const current = generation.current;
        loading.current = true;
        setLoadingMore(true);
        setMoreError(false);

        getAccountActivity(accountId, next)
            .then((page: ActivityPage) => {
                if (current !== generation.current) return;
                setItems((shown) => {
                    const seen = new Set((shown ?? []).map((item) => item.key));

                    return [...(shown ?? []), ...page.items.filter((item) => !seen.has(item.key))];
                });
                setNext(page.next);
            })
            .catch(() => current === generation.current && setMoreError(true))
            .finally(() => {
                if (current !== generation.current) return;
                loading.current = false;
                setLoadingMore(false);
            });
    }, [accountId, next]);

    // The observer fires once on observing, so a page that leaves the end in view loads the one after it too
    useEffect(() => {
        if (!sentinel || !next || moreError || typeof IntersectionObserver === 'undefined') return;

        const observer = new IntersectionObserver((entries) => entries[0]?.isIntersecting && loadMore(), { rootMargin: '400px 0px' });
        observer.observe(sentinel);

        return () => observer.disconnect();
    }, [sentinel, next, moreError, loadMore]);

    let body: React.ReactNode;

    if (items === null) {
        body = error ? (
            <div className="flex items-center gap-2 py-2 text-sm text-muted-foreground">
                <span>Couldn’t load the activity.</span>
                <Button variant="outline" size="sm" onClick={loadFirst}>
                    Try again
                </Button>
            </div>
        ) : (
            <RowsSkeleton />
        );
    } else if (items.length === 0) {
        body = (
            <EmptyState
                className="py-8"
                title="Nothing here yet"
                body="Transactions on this account and the balances you update show here, newest first."
            />
        );
    } else {
        body = (
            <div className="divide-y">
                {items.map((item) =>
                    item.type === 'transaction' ? (
                        <TransactionRow
                            key={item.key}
                            item={item}
                            isDebt={isDebt}
                            // A transfer leg opens its transfer, not the usual edit
                            onOpen={isLeg(item.transaction) ? onOpenTransfer : onOpenTransaction}
                        />
                    ) : (
                        <CheckRow key={item.key} item={item} onRemoved={onCheckRemoved} />
                    ),
                )}
            </div>
        );
    }

    return (
        <Panel title="Activity" index={index}>
            {body}
            {items !== null && next && <div ref={setSentinel} className="h-px" aria-hidden="true" />}
            {loadingMore && <RowsSkeleton rows={2} />}
            {moreError && (
                <div className="flex items-center gap-2 pt-2 text-sm text-muted-foreground">
                    <span>Couldn’t load more.</span>
                    <Button variant="outline" size="sm" onClick={loadMore}>
                        Try again
                    </Button>
                </div>
            )}
        </Panel>
    );
}
