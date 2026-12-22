import { BankIcon, CreditCardIcon } from '@phosphor-icons/react';

import { dayLabel } from '@/components/Accounts/format';
import { amount } from '@/components/Wallet/format';
import type { NeedsYouItem } from './NeedsYou';
import type { NewNumber } from './types';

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
