import { BankIcon, CoinsIcon, CreditCardIcon } from '@phosphor-icons/react';

import { dayLabel, dueBy, dueIn, signedAmount } from '@/components/Accounts/format';
import KindTile from '@/components/Accounts/KindTile';
import type { AccountKind } from '@/components/Accounts/types';
import { amount } from '@/components/Wallet/format';
import type { NeedsYouItem } from './NeedsYou';
import type { DueSoon, NewNumber, NoRate, OffBy } from './types';

// More new numbers than this fold into one item, as new brands do
const SHOWN_NUMBERS = 3;

// "New card ending 1234"
export const newNumberTitle = (number: string) => `New card ending ${number}`;

// "Used at Carrefour · 3 Dec", or "3 transactions · latest 3 Dec"
export const newNumberDetail = (item: NewNumber, today = new Date()): string => {
    const day = dayLabel(item.created_at, today);

    if (item.transactions > 1) return `${amount(item.transactions)} transactions · latest ${day}`;

    return item.brand ? `Used at ${item.brand} · ${day}` : `Used on ${day}`;
};

// "12 transactions without an account"
export const withoutAccountTitle = (count: number) =>
    count === 1 ? '1 transaction without an account' : `${amount(count)} transactions without an account`;

// "Travel card due in 4 days"
export const dueSoonTitle = (item: DueSoon, today = new Date()) => `${item.account.name} ${dueIn(item.on, today)}`;

// "Everyday is off by 23.40", whichever way it's off
export const offByTitle = (item: OffBy) => `${item.account.name} is off by ${amount(Math.abs(item.difference), 2)}`;

// "The bank said 12,410.00 on 3 Dec"
export const offByDetail = (item: OffBy, today = new Date()) => `The bank said ${signedAmount(item.bank, 2)} on ${dayLabel(item.day, today)}`;

// "No rate for KWD"
export const noRateTitle = (item: NoRate) => `No rate for ${item.currency}`;

// Where Needs you's Set goes: Settings, at its exchange rates
export const RATES_HREF = '/settings#rates';

// The account's own tile; the title already names it
function AccountTile({ kind }: { kind: AccountKind }) {
    return (
        <span aria-hidden="true" className="contents">
            <KindTile kind={kind} />
        </span>
    );
}

// An account's look (ink), for a number that's waiting for one
function NumberTile() {
    return (
        <span className="grid size-9 place-items-center rounded-[10px] bg-primary text-primary-foreground" aria-hidden="true">
            <CreditCardIcon size={18} weight="bold" />
        </span>
    );
}

// Quiet, like the other "fix this" rows
function NoAccountTile() {
    return (
        <span
            className="grid size-9 place-items-center rounded-[10px] bg-secondary text-muted-foreground ring-1 ring-border ring-inset"
            aria-hidden="true"
        >
            <BankIcon size={18} weight="bold" />
        </span>
    );
}

// One item per new number, newest first; past three they fold into one that starts with the newest
export function newNumberItems(
    numbers: { count: number; items: NewNumber[] } | undefined,
    onChoose: (item: NewNumber) => void,
    today = new Date(),
): NeedsYouItem[] {
    if (!numbers || numbers.count === 0 || numbers.items.length === 0) return [];

    if (numbers.count > SHOWN_NUMBERS) {
        return [
            {
                key: 'new-numbers',
                tile: <NumberTile />,
                title: `${amount(numbers.count)} new card numbers`,
                detail: `Ending ${numbers.items
                    .slice(0, SHOWN_NUMBERS)
                    .map((item) => item.number)
                    .join(', ')}`,
                action: 'Choose account',
                onAction: () => onChoose(numbers.items[0]),
            },
        ];
    }

    return numbers.items.map((item) => ({
        key: `new-number-${item.number}`,
        tile: <NumberTile />,
        title: newNumberTitle(item.number),
        detail: newNumberDetail(item, today),
        action: 'Choose account',
        onAction: () => onChoose(item),
    }));
}

// A card payment due within 5 days, one item per card; it leaves once payments cover what the statement said
export function dueSoonItems(
    dueSoon: { count: number; items: DueSoon[] } | undefined,
    onSee: (item: DueSoon) => void,
    today = new Date(),
): NeedsYouItem[] {
    if (!dueSoon || dueSoon.count === 0) return [];

    return dueSoon.items.map((item) => ({
        key: `due-${item.account.id}-${item.on}`,
        tile: <AccountTile kind={item.account.kind} />,
        title: dueSoonTitle(item, today),
        detail: dueBy(item),
        action: 'See',
        onAction: () => onSee(item),
    }));
}

// The latest gap per account the bank disagrees with; it leaves once the difference is added or marked right
export function offByItems(
    offBy: { count: number; items: OffBy[] } | undefined,
    onReview: (item: OffBy) => void,
    today = new Date(),
): NeedsYouItem[] {
    if (!offBy || offBy.count === 0) return [];

    return offBy.items.map((item) => ({
        key: `off-by-${item.account.id}-${item.check_id}`,
        tile: <AccountTile kind={item.account.kind} />,
        title: offByTitle(item),
        detail: offByDetail(item, today),
        action: 'Review',
        onAction: () => onReview(item),
    }));
}

// Quiet, like the other "fix this" rows
function NoRateTile() {
    return (
        <span
            className="grid size-9 place-items-center rounded-[10px] bg-secondary text-muted-foreground ring-1 ring-border ring-inset"
            aria-hidden="true"
        >
            <CoinsIcon size={18} weight="bold" />
        </span>
    );
}

// A currency accounts are in with no rate at all: its accounts stay out of net worth until one is typed in Settings
export function noRateItems(noRate: { count: number; items: NoRate[] } | undefined, onSet: (item: NoRate) => void): NeedsYouItem[] {
    if (!noRate || noRate.count === 0) return [];

    return noRate.items.map((item) => ({
        key: `no-rate-${item.currency}`,
        tile: <NoRateTile />,
        title: noRateTitle(item),
        detail: 'Type one so its accounts count in net worth',
        action: 'Set',
        onAction: () => onSet(item),
    }));
}

export function noAccountItem(count: number | undefined, onChoose: () => void): NeedsYouItem[] {
    if (!count) return [];

    return [
        {
            key: 'no-account',
            tile: <NoAccountTile />,
            title: withoutAccountTitle(count),
            detail: 'Choose where each one is',
            action: 'Choose',
            onAction: onChoose,
        },
    ];
}
