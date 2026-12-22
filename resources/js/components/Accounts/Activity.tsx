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
import { accountError, acceptBalanceCheck, addCheckDifference, deleteBalanceCheck, getAccountActivity } from '@/Api/accounts';
import { cn } from '@/lib/utils';
import { checkSource, checkStateText, dayLabel, signedAmount } from './format';
import type { ActivityItem, ActivityPage, ActivityTransaction } from './types';

type CheckItem = Extract<ActivityItem, { type: 'check' }>;
type TransactionItem = Extract<ActivityItem, { type: 'transaction' }>;

// A check to scroll to and briefly highlight: by its id, else the day's check that's off. A new nonce asks again.
export interface CheckFocus {
    checkId?: number | null;
    day?: string | null;
    nonce: number;
}

// How long a check stays highlighted after Review brings it into view
const HIGHLIGHT_MS = 1600;

// Review loads older pages until its check is there, this many at most (the gaps it points at are from the last 60 days)
const FOCUS_PAGES = 10;

const isCheck = (item: ActivityItem): item is CheckItem => item.type === 'check';

const dayOfItem = (item: ActivityItem) => item.at.slice(0, 10);

// The check a focus points at, among the rows loaded so far
const findCheck = (items: ActivityItem[], focus: CheckFocus): CheckItem | null => {
    const checks = items.filter(isCheck);

    if (focus.checkId) return checks.find((check) => check.id === focus.checkId) ?? null;
    if (!focus.day) return null;

    const sameDay = checks.filter((check) => dayOfItem(check) === focus.day);

    // Newest first, so the first is the day's last check, the one a gap belongs to
    return sameDay.find((check) => check.state === 'off') ?? sameDay[0] ?? null;
};

interface ActivityProps {
    accountId: number;
    // Bumped when something changed, so the list starts again from the newest
    version: number;
    isDebt: boolean;
    // The account's currency when it isn't the app's: its rows are in it, and the panel says so once
    currency?: string | null;
    index: number;
    // Opens the usual transaction edit; rows aren't buttons without it
    onOpenTransaction?: (transaction: ActivityTransaction) => void;
    // Opens a transfer leg's transfer (or, while it waits, where it went); a leg's row isn't a button without it
    onOpenTransfer?: (transaction: ActivityTransaction) => void;
    // After a typed balance is removed; without it there's no remove button
    onCheckRemoved?: () => void;
    // After Add the difference or It's right on a check that's off; without it an off check offers neither
    onCheckSettled?: () => void;
    // A check to bring into view (Review)
    focus?: CheckFocus | null;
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

type Settle = 'difference' | 'accept';

const SETTLE_FAILED: Record<Settle, string> = {
    difference: 'Couldn’t add the difference. Try again.',
    accept: 'Couldn’t save that. Try again.',
};

const SETTLED: Record<Settle, string> = { difference: 'Difference added', accept: 'Marked right' };

interface CheckRowProps {
    item: CheckItem;
    // A foreign account's code, said with the bank's balance
    currency?: string | null;
    onRemoved?: () => void;
    onSettled?: () => void;
    highlighted: boolean;
    rowRef: (element: HTMLDivElement | null) => void;
}

// A balance the bank gave: a quiet row between the transactions, saying whether the app agreed with it.
// A typed one can be removed with no confirmation: it's as easy to type again.
// One that's off offers two quiet ways out: add the difference as a transaction, or say the bank is right as it is.
function CheckRow({ item, currency, onRemoved, onSettled, highlighted, rowRef }: CheckRowProps) {
    const [removing, setRemoving] = useState(false);
    const [failed, setFailed] = useState(false);
    const [settling, setSettling] = useState<Settle | null>(null);
    const [settled, setSettled] = useState<Settle | null>(null);
    const [settleError, setSettleError] = useState<string | null>(null);
    const [shownItem, setShownItem] = useState(item);
    const removable = item.source === 'typed' && onRemoved;
    const balance = currency ? `${currency} ${signedAmount(item.balance, 2)}` : signedAmount(item.balance, 2);
    const state = checkStateText(item.state, item.difference);
    const off = item.state === 'off' && state !== null;
    const busy = removing || settling !== null;

    // Fresh data after a change: the row says what the server says again
    if (shownItem !== item) {
        setShownItem(item);
        setSettled(null);
    }

    const remove = () => {
        if (!onRemoved || busy) return;

        setRemoving(true);
        setFailed(false);
        deleteBalanceCheck(item.id)
            .then(onRemoved)
            .catch(() => {
                setFailed(true);
                setRemoving(false);
            });
    };

    const settle = (kind: Settle) => {
        if (!onSettled || busy || settled) return;

        setSettling(kind);
        setSettleError(null);
        // Posts the difference this row shows, never a freshly computed one, so a stale screen can't write the wrong amount
        (kind === 'difference' ? addCheckDifference(item.id, item.difference as number) : acceptBalanceCheck(item.id))
            .then(() => {
                // The action turns into a check until the page's data comes back with the new state
                setSettled(kind);
                onSettled();
            })
            .catch((reason: unknown) => setSettleError(accountError(reason, SETTLE_FAILED[kind])))
            .finally(() => setSettling(null));
    };

    const where = [dayLabel(item.at), item.source !== 'typed' ? checkSource(item.source) : null].filter(Boolean).join(' · ');
    const action = 'font-semibold text-info hover:underline disabled:opacity-50 disabled:no-underline';

    // The divider between rows sits on this plain wrapper, so the highlight's rounded corners never bend it
    return (
        <div ref={rowRef} tabIndex={-1} className="outline-none">
            <div
                className={cn(
                    '-mx-2 grid items-center gap-x-3 rounded-xl px-2 py-2.5 transition-[background-color,opacity] ease-out-quint',
                    removable ? 'grid-cols-[36px_minmax(0,1fr)_auto]' : 'grid-cols-[36px_minmax(0,1fr)]',
                    // In quickly, out slowly
                    highlighted ? 'bg-secondary duration-300' : 'duration-700',
                    'motion-reduce:duration-150',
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
                    {failed ? (
                        'Couldn’t remove it. Try again.'
                    ) : (
                        <>
                            {where}
                            {state && (
                                <>
                                    {' · '}
                                    <span className={cn(off && 'font-semibold text-warning tabular')}>{state}</span>
                                </>
                            )}
                        </>
                    )}
                </span>
                {removable && (
                    <button
                        type="button"
                        onClick={remove}
                        disabled={busy}
                        className="col-start-3 row-span-2 row-start-1 grid size-8 place-items-center rounded-full text-muted-foreground transition-colors duration-150 hover:bg-secondary hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                        aria-label={`Remove the balance of ${balance} on ${dayLabel(item.at)}`}
                    >
                        <XIcon size={14} weight="bold" aria-hidden="true" />
                    </button>
                )}
                {off && onSettled && (
                    <div className={cn('col-start-2 flex flex-wrap items-center gap-x-4 gap-y-1 pt-1.5 text-[12.5px]', removable && 'col-span-2')}>
                        {settled ? (
                            <span className="inline-flex items-center gap-1 font-semibold text-success">
                                <CheckIcon size={13} weight="bold" aria-hidden="true" />
                                {SETTLED[settled]}
                            </span>
                        ) : (
                            <>
                                <button type="button" onClick={() => settle('difference')} disabled={busy} className={action}>
                                    {settling === 'difference' ? 'Adding…' : 'Add the difference'}
                                </button>
                                <button type="button" onClick={() => settle('accept')} disabled={busy} className={action}>
                                    {settling === 'accept' ? 'Saving…' : 'It’s right'}
                                </button>
                            </>
                        )}
                        {settleError && (
                            <span className="basis-full text-destructive" role="alert">
                                {settleError}
                            </span>
                        )}
                    </div>
                )}
            </div>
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
export default function Activity({
    accountId,
    version,
    isDebt,
    currency = null,
    index,
    onOpenTransaction,
    onOpenTransfer,
    onCheckRemoved,
    onCheckSettled,
    focus = null,
}: ActivityProps) {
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

    // Review: once its check is loaded, scroll it into view and highlight it; until then, load older pages (a few at most,
    // and none past its day). Each focus is dealt with once, so the reload after a change doesn't scroll again.
    const rows = useRef(new Map<number, HTMLDivElement>());
    const handled = useRef<number | null>(null);
    const focusPages = useRef<{ nonce: number; pages: number }>({ nonce: -1, pages: 0 });
    const [highlight, setHighlight] = useState<{ id: number; nonce: number } | null>(null);

    useEffect(() => {
        if (!focus || handled.current === focus.nonce || items === null) return;

        const target = findCheck(items, focus);

        if (target) {
            handled.current = focus.nonce;
            const row = rows.current.get(target.id);
            const still = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            row?.scrollIntoView?.({ behavior: still ? 'auto' : 'smooth', block: 'center' });
            row?.focus({ preventScroll: true });
            setHighlight({ id: target.id, nonce: focus.nonce });
            return;
        }

        if (focusPages.current.nonce !== focus.nonce) focusPages.current = { nonce: focus.nonce, pages: 0 };

        const last = items[items.length - 1];
        const pastDay = Boolean(focus.day && last && dayOfItem(last) < focus.day);

        if (!next || moreError || pastDay || focusPages.current.pages >= FOCUS_PAGES) {
            handled.current = focus.nonce;
            return;
        }

        if (!loading.current) {
            focusPages.current.pages += 1;
            loadMore();
        }
    }, [focus, items, next, moreError, loadMore]);

    useEffect(() => {
        if (!highlight) return;

        const timer = window.setTimeout(() => setHighlight(null), HIGHLIGHT_MS);

        return () => window.clearTimeout(timer);
    }, [highlight]);

    const rowRef = (id: number) => (element: HTMLDivElement | null) => {
        if (element) rows.current.set(id, element);
        else rows.current.delete(id);
    };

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
                        <CheckRow
                            key={item.key}
                            item={item}
                            currency={currency}
                            onRemoved={onCheckRemoved}
                            onSettled={onCheckSettled}
                            highlighted={highlight?.id === item.id}
                            rowRef={rowRef(item.id)}
                        />
                    ),
                )}
            </div>
        );
    }

    return (
        <Panel
            title="Activity"
            index={index}
            aside={currency ? <p className="text-right text-[12.5px] text-muted-foreground">In {currency}</p> : undefined}
        >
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
