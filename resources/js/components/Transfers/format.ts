import { dayLabel } from '@/components/Accounts/format';
import type { AccountSummary } from '@/components/Accounts/types';
import type { Direction } from '@/components/Home/types';
import { amount, toAmount } from '@/components/Wallet/format';
import type { TransferInfo, TransferLeg, TransferPair } from './types';

// A side the app doesn't know: one-sided on purpose, or its account was deleted
export const UNTRACKED = 'an account you don’t track';

// One side of a transfer, rather than a brand's transaction
export const isLeg = <T extends { transfer?: TransferInfo | null }>(transaction: T): transaction is T & { transfer: TransferInfo } =>
    Boolean(transaction.transfer);

// Which way the leg moved: the server's direction, else which side of the transfer it is
export const legDirection = (leg: Pick<TransferLeg, 'id' | 'direction' | 'transfer'>): Direction =>
    leg.direction ?? (leg.transfer.in_transaction_id === leg.id ? 'in' : 'out');

// A card or loan payment reads "Payment from Everyday" on the card's page
const isPayment = (label: string) => label === 'Card payment' || label === 'Loan payment';

const sideName = (side: AccountSummary | null | undefined) => side?.name ?? UNTRACKED;

// A transfer side's own name; "No account" when its leg exists but none is picked yet (e.g. a pasted card
// payment); the untracked wording only when there's no leg on that side at all (B3)
const sideLabel = (transfer: Pick<TransferInfo, 'from' | 'to' | 'out_transaction_id' | 'in_transaction_id'>, side: 'from' | 'to'): string => {
    const account = transfer[side];
    if (account) return account.name;

    const hasLeg = side === 'from' ? transfer.out_transaction_id !== null : transfer.in_transaction_id !== null;

    return hasLeg ? 'No account' : UNTRACKED;
};

// A leg still waiting for its other side asks this, in its row and in Needs you
export const settleQuestion = (direction: Direction) => (direction === 'in' ? 'Where did it come from?' : 'Where did it go?');

// A row in a list, for the whole transfer: "Everyday → Travel card". A waiting leg says the side it has: "From Everyday", "To Rainy day".
export const transferTitle = (leg: Pick<TransferLeg, 'id' | 'direction' | 'account' | 'transfer'>): string => {
    const { transfer } = leg;

    if (transfer.waiting) {
        const incoming = legDirection(leg) === 'in';
        const own = (incoming ? transfer.to : transfer.from) ?? leg.account;

        return own ? `${incoming ? 'To' : 'From'} ${own.name}` : transfer.label;
    }

    return `${sideLabel(transfer, 'from')} → ${sideLabel(transfer, 'to')}`;
};

// A leg on its own account's page, from that account's side: "To Rainy day", "Payment from Everyday". A waiting one is its label.
export const legTitle = (leg: Pick<TransferLeg, 'id' | 'direction' | 'transfer'>): string => {
    const { transfer } = leg;

    if (transfer.waiting) return transfer.label;
    if (legDirection(leg) === 'out') return `To ${sideLabel(transfer, 'to')}`;

    return `${isPayment(transfer.label) ? 'Payment from' : 'From'} ${sideLabel(transfer, 'from')}`;
};

// Money moved, nothing spent: always positive, no sign
export const transferAmount = (leg: Pick<TransferLeg, 'amount'>): string => amount(Math.abs(toAmount(leg.amount)), 2);

// On an account's page the leg moved its balance: "+2,000.00" in, "2,000.00" out, like the page's other rows
export const legAmount = (leg: Pick<TransferLeg, 'id' | 'amount' | 'direction' | 'transfer'>): string =>
    `${legDirection(leg) === 'in' ? '+' : ''}${transferAmount(leg)}`;

// "2,900.00 from Everyday to Travel card · 1 Dec"
export const transferSummary = (leg: Pick<TransferLeg, 'created_at' | 'transfer'>, today = new Date()): string =>
    `${amount(Math.abs(toAmount(leg.transfer.amount)), 2)} from ${sideLabel(leg.transfer, 'from')} to ${sideLabel(leg.transfer, 'to')} · ${dayLabel(leg.created_at, today)}`;

// Both legs, or the one a one-sided transfer has
export const hasBothSides = (transfer: Pick<TransferInfo, 'out_transaction_id' | 'in_transaction_id'>): boolean =>
    Boolean(transfer.out_transaction_id && transfer.in_transaction_id);

// What Unlink keeps
export const unlinkHint = (transfer: TransferInfo): string =>
    hasBothSides(transfer) ? 'Both stay, as two separate transactions.' : 'It stays, as a transaction of its own.';

// What Delete takes, for its confirmation
export const deleteHint = (leg: Pick<TransferLeg, 'transfer'>): string => {
    const { transfer } = leg;

    if (hasBothSides(transfer)) {
        return `Both sides are removed: the money out of ${sideLabel(transfer, 'from')} and into ${sideLabel(transfer, 'to')}. This can’t be undone.`;
    }

    const hasOwn = transfer.out_transaction_id !== null || transfer.in_transaction_id !== null;
    const side: 'from' | 'to' = transfer.out_transaction_id !== null ? 'from' : 'to';

    return hasOwn
        ? `Its transaction on ${sideLabel(transfer, side)} is removed. This can’t be undone.`
        : 'Its transaction is removed. This can’t be undone.';
};

// Needs you: "Where did 2,000.00 go?" / "Where did 2,000.00 come from?"
export const waitingTitle = (leg: Pick<TransferLeg, 'id' | 'amount' | 'direction' | 'transfer'>): string =>
    `Where did ${transferAmount(leg)} ${legDirection(leg) === 'in' ? 'come from' : 'go'}?`;

// "Left Everyday on 1 Dec" / "Reached Rainy day on 1 Dec"
export const waitingDetail = (leg: Pick<TransferLeg, 'id' | 'created_at' | 'direction' | 'account' | 'transfer'>, today = new Date()): string => {
    const day = dayLabel(leg.created_at, today);
    const incoming = legDirection(leg) === 'in';
    const own = leg.account ?? (incoming ? leg.transfer.to : leg.transfer.from);

    if (incoming) return own ? `Reached ${own.name} on ${day}` : `Came in on ${day}`;

    return own ? `Left ${own.name} on ${day}` : `Went out on ${day}`;
};

// Needs you: "Looks like a transfer" / "Looks like 3 transfers"
export const suggestionTitle = (count: number): string => (count === 1 ? 'Looks like a transfer' : `Looks like ${amount(count)} transfers`);

// "2,000.00 from Everyday to Rainy day · 1 Dec"
export const pairDetail = (pair: TransferPair, today = new Date()): string =>
    `${amount(Math.abs(toAmount(pair.out.amount)), 2)} from ${sideName(pair.out.account)} to ${sideName(pair.in.account)} · ${dayLabel(pair.out.created_at, today)}`;

// The pair's title in the Check sheet: "Everyday → Rainy day"
export const pairTitle = (pair: TransferPair): string => `${sideName(pair.out.account)} → ${sideName(pair.in.account)}`;

// When each side happened: "1 Dec", or "Out 1 Dec · in 3 Dec" when the money took days to arrive
export const pairDays = (pair: TransferPair, today = new Date()): string => {
    const left = dayLabel(pair.out.created_at, today);
    const arrived = dayLabel(pair.in.created_at, today);

    return left === arrived ? left : `Out ${left} · in ${arrived}`;
};

// A pair's key, for lists and what's been checked
export const pairKey = (pair: TransferPair): string => `${pair.out.id}-${pair.in.id}`;
