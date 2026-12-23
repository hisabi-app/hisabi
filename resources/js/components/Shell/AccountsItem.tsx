import { Link, usePage } from '@inertiajs/react';
import { CaretRightIcon } from '@phosphor-icons/react';
import { useEffect, useId, useRef, useState, type KeyboardEvent, type MouseEvent, type PointerEvent } from 'react';

import { sidebarFigure, signedAmount } from '@/components/Accounts/format';
import { GROUPS, kindLook } from '@/components/Accounts/kinds';
import { Popover, PopoverAnchor, PopoverContent } from '@/components/ui/popover';
import { isForeign, moneyIn } from '@/components/Wallet/format';
import { cn } from '@/lib/utils';
import { ACCOUNTS_ITEM, type NavAccount, type Navigation } from './navigation';

// Long enough that passing the mouse over the item doesn't flash the panel
export const OPEN_DELAY = 150;
// Long enough to cross the gap between the item and the panel
export const CLOSE_DELAY = 200;

// A hover closes when the mouse leaves; a click or a key keeps the panel until Escape, a click outside or a choice
type OpenedBy = 'hover' | 'click' | 'keyboard';

// The same as the sidebar's other items
const itemClass = (current: boolean) =>
    cn(
        'flex items-center gap-2.5 rounded-[11px] px-2.5 py-2 text-[13.5px] font-medium transition-colors duration-150',
        current ? 'bg-secondary font-semibold' : 'hover:bg-secondary/70',
    );

const Dot = ({ label }: { label: string }) => <span className="size-1.5 shrink-0 rounded-full bg-info" role="img" aria-label={label} />;

function AccountRow({ account, current, onChoose }: { account: NavAccount; current: boolean; onChoose: () => void }) {
    const Icon = kindLook(account.kind).icon;
    // In the app's currency, so the list adds up; one in another currency says its own amount on hover
    const figure = sidebarFigure(account);
    const own = isForeign(account.currency) ? moneyIn(account.shown, account.currency, 2) : undefined;

    return (
        <Link
            href={`/accounts/${account.id}`}
            onClick={onChoose}
            aria-current={current ? 'page' : undefined}
            className={cn(
                'flex items-center gap-2.5 rounded-[11px] px-2.5 py-[7px] text-[13px] font-medium transition-colors duration-150',
                current ? 'bg-secondary font-semibold' : 'hover:bg-secondary/70',
            )}
        >
            <Icon
                size={18}
                weight={current ? 'fill' : 'regular'}
                className={cn('shrink-0', current ? 'text-foreground' : 'text-muted-foreground')}
                aria-hidden="true"
            />
            <span className="min-w-0 truncate" title={account.name}>
                {account.name}
            </span>
            {/* The words are on its page and in Needs you; here it's only a nudge */}
            {account.attention && <Dot label="Needs a look" />}
            <span className="ml-auto shrink-0 pl-2 text-[12.5px] font-semibold font-rounded tabular" title={own}>
                {/* No rate yet: its own amount, with its code so it isn't read as the app's */}
                {figure.currency && <small className="mr-1 text-[10.5px] font-semibold text-muted-foreground">{figure.currency}</small>}
                {figure.text}
            </span>
        </Link>
    );
}

interface PanelItemProps {
    accounts: NavAccount[];
    netWorth: number | null;
    path: string;
    current: boolean;
}

// The item with its panel: hover (after a moment) or a click opens it; a click on an open panel's item goes to the
// Accounts page, so pointing and clicking works like any link. Enter, Space or → open it from the keyboard and move
// into the rows, ↑ ↓ move between them, ← or Escape come back.
function WithPanel({ accounts, netWorth, path, current }: PanelItemProps) {
    const [open, setOpen] = useState(false);
    const openedBy = useRef<OpenedBy>('hover');
    const timer = useRef<number | undefined>(undefined);
    // Focus goes back to the item only when it was in the panel (Escape, ←), never on a hover's close
    const refocus = useRef(false);
    // Found by id rather than ref: the popover's content doesn't forward one
    const itemId = useId();
    const panelId = useId();
    const item = () => document.getElementById(itemId);
    const panel = () => document.getElementById(panelId);
    const attention = accounts.some((account) => account.attention);

    const wait = (then: () => void, delay: number) => {
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(then, delay);
    };

    const show = (by: OpenedBy) => {
        window.clearTimeout(timer.current);
        openedBy.current = by;
        refocus.current = false;
        setOpen(true);
    };

    const hide = (backToItem = false) => {
        window.clearTimeout(timer.current);
        refocus.current = backToItem;
        setOpen(false);
    };

    // Choosing a page closes it, whichever way it was chosen
    useEffect(() => {
        window.clearTimeout(timer.current);
        setOpen(false);
    }, [path]);

    useEffect(() => () => window.clearTimeout(timer.current), []);

    const rows = () => Array.from(panel()?.querySelectorAll<HTMLElement>('a[href]') ?? []);

    // A mouse only: a tap is a click
    const pointerEnter = (event: PointerEvent) => {
        if (event.pointerType !== 'mouse') return;

        window.clearTimeout(timer.current);
        if (!open) wait(() => show('hover'), OPEN_DELAY);
    };

    const pointerLeave = (event: PointerEvent) => {
        if (event.pointerType !== 'mouse') return;

        window.clearTimeout(timer.current);
        if (open && openedBy.current === 'hover') wait(() => hide(), CLOSE_DELAY);
    };

    const click = (event: MouseEvent) => {
        // With a modifier it's a link like any other (a new tab)
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return;

        // Open: on to the Accounts page
        if (open) {
            hide();
            return;
        }

        event.preventDefault();
        // A screen reader's click comes with no pointer (detail 0): straight into the rows, as from the keyboard
        show(event.detail === 0 ? 'keyboard' : 'click');
    };

    const itemKeyDown = (event: KeyboardEvent<HTMLAnchorElement>) => {
        if (!['Enter', ' ', 'ArrowRight'].includes(event.key) || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

        event.preventDefault();

        if (open) {
            // Opened by the mouse while the item had focus: it stays now, and focus moves in
            window.clearTimeout(timer.current);
            openedBy.current = 'keyboard';
            rows()[0]?.focus();
        } else {
            show('keyboard');
        }
    };

    const panelKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
        const all = rows();
        const at = all.indexOf(document.activeElement as HTMLElement);
        const go = (index: number) => {
            event.preventDefault();
            all[(index + all.length) % all.length]?.focus();
        };

        if (event.key === 'ArrowDown') go(at + 1);
        else if (event.key === 'ArrowUp') go(at < 0 ? -1 : at - 1);
        else if (event.key === 'Home') go(0);
        else if (event.key === 'End') go(-1);
        else if (event.key === 'ArrowLeft') {
            event.preventDefault();
            hide(true);
        }
    };

    return (
        <Popover open={open} onOpenChange={(next) => (next ? show('click') : hide(refocus.current))}>
            <PopoverAnchor asChild>
                <Link
                    id={itemId}
                    href={ACCOUNTS_ITEM.href}
                    aria-current={current ? 'page' : undefined}
                    aria-haspopup="dialog"
                    aria-expanded={open}
                    aria-controls={open ? panelId : undefined}
                    onClick={click}
                    onKeyDown={itemKeyDown}
                    onPointerEnter={pointerEnter}
                    onPointerLeave={pointerLeave}
                    className={cn(itemClass(current), open && !current && 'bg-secondary/70')}
                >
                    <ACCOUNTS_ITEM.icon
                        size={18}
                        weight={current ? 'fill' : 'regular'}
                        className={cn('shrink-0', current ? 'text-foreground' : 'text-muted-foreground')}
                        aria-hidden="true"
                    />
                    <span>{ACCOUNTS_ITEM.label}</span>
                    {attention && <Dot label="An account needs a look" />}
                    {/* Hidden when an older server doesn't send it */}
                    {netWorth != null && (
                        <span className="ml-auto shrink-0 pl-1 text-[12.5px] font-semibold font-rounded tabular">
                            <span className="sr-only">Net worth </span>
                            {signedAmount(netWorth)}
                        </span>
                    )}
                </Link>
            </PopoverAnchor>
            <PopoverContent
                id={panelId}
                side="right"
                align="start"
                // To the sidebar's edge (its 10px padding), then the 12px it keeps from the window
                sideOffset={22}
                alignOffset={-4}
                collisionPadding={12}
                aria-label="Accounts"
                onOpenAutoFocus={(event) => {
                    // A click leaves it to Radix, which focuses the panel itself so ↓ finds the rows
                    if (openedBy.current === 'click') return;

                    // A hover leaves focus where it was
                    event.preventDefault();
                    if (openedBy.current === 'keyboard') rows()[0]?.focus();
                }}
                onCloseAutoFocus={(event) => {
                    event.preventDefault();
                    if (refocus.current) item()?.focus();
                    refocus.current = false;
                }}
                onEscapeKeyDown={() => {
                    refocus.current = panel()?.contains(document.activeElement) ?? false;
                }}
                // The item handles its own clicks: open, or on to the page
                onInteractOutside={(event) => {
                    if (item()?.contains(event.target as Node)) event.preventDefault();
                }}
                onPointerEnter={pointerEnter}
                onPointerLeave={pointerLeave}
                onKeyDown={panelKeyDown}
                className="max-h-(--radix-popover-content-available-height) w-[264px] overflow-y-auto overscroll-contain bg-card p-1.5 ring-0 duration-200 ease-out-quint [scrollbar-width:thin] motion-reduce:[--tw-enter-scale:1] motion-reduce:[--tw-enter-translate-x:0] motion-reduce:[--tw-exit-scale:1]"
            >
                {GROUPS.map((group) => {
                    const members = accounts.filter((account) => account.group === group.key);
                    const labelId = `${panelId}-${group.key}`;

                    return (
                        members.length > 0 && (
                            <div key={group.key} role="group" aria-labelledby={labelId} className="grid gap-0.5">
                                <p id={labelId} className="px-2.5 pt-2.5 pb-1 text-[11.5px] font-semibold text-muted-foreground">
                                    {group.label}
                                </p>
                                {members.map((account) => (
                                    <AccountRow
                                        key={account.id}
                                        account={account}
                                        current={path === `/accounts/${account.id}`}
                                        onChoose={() => hide()}
                                    />
                                ))}
                            </div>
                        )
                    );
                })}
                <div className="mt-1.5 border-t pt-1.5">
                    <Link
                        href={ACCOUNTS_ITEM.href}
                        onClick={() => hide()}
                        aria-current={path === ACCOUNTS_ITEM.href ? 'page' : undefined}
                        className="flex items-center gap-2.5 rounded-[11px] px-2.5 py-[7px] text-[13px] font-medium transition-colors duration-150 hover:bg-secondary/70"
                    >
                        All accounts
                        <CaretRightIcon size={12} weight="bold" className="ml-auto text-muted-foreground" aria-hidden="true" />
                    </Link>
                </div>
            </PopoverContent>
        </Popover>
    );
}

// The sidebar's Accounts item: net worth, and every open account in a panel beside it. With no accounts yet it's
// just the way to the Accounts page, to add the first one.
export default function AccountsItem({ nav }: { nav: Navigation }) {
    const path = usePage().url.split('?')[0];
    const current = path === ACCOUNTS_ITEM.href || path.startsWith(`${ACCOUNTS_ITEM.href}/`);
    const accounts = nav.accounts ?? [];

    if (accounts.length === 0) {
        return (
            <Link href={ACCOUNTS_ITEM.href} aria-current={current ? 'page' : undefined} className={itemClass(current)}>
                <ACCOUNTS_ITEM.icon
                    size={18}
                    weight={current ? 'fill' : 'regular'}
                    className={current ? 'text-foreground' : 'text-muted-foreground'}
                    aria-hidden="true"
                />
                <span>{ACCOUNTS_ITEM.label}</span>
            </Link>
        );
    }

    return <WithPanel accounts={accounts} netWorth={nav.net_worth ?? null} path={path} current={current} />;
}
