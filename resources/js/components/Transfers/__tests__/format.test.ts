import { expect, it } from '@jest/globals';

import type { Transaction } from '@/components/Home/types';
import { daySpent } from '@/Utils/transactions';
import {
    deleteHint,
    isLeg,
    legAmount,
    legTitle,
    pairDays,
    pairDetail,
    pairTitle,
    settleQuestion,
    suggestionTitle,
    transferAmount,
    transferSummary,
    transferTitle,
    unlinkHint,
    waitingDetail,
    waitingTitle,
} from '../format';
import type { TransferInfo, TransferLeg } from '../types';

const today = new Date(2026, 11, 22);
const everyday = { id: 3, name: 'Everyday', kind: 'current' as const };
const card = { id: 5, name: 'Travel card', kind: 'credit_card' as const };
const rainyDay = { id: 6, name: 'Rainy day', kind: 'savings' as const };

const info = (overrides: Partial<TransferInfo> = {}): TransferInfo => ({
    id: 12,
    label: 'Card payment',
    from: everyday,
    to: card,
    out_transaction_id: 991,
    in_transaction_id: 992,
    amount: 2900,
    received_amount: 2900,
    waiting: false,
    untracked: false,
    ...overrides,
});

const leg = (overrides: Partial<TransferLeg> = {}, transfer: Partial<TransferInfo> = {}): TransferLeg => ({
    id: 991,
    amount: 2900,
    note: null,
    created_at: '2026-12-01',
    direction: 'out',
    account: everyday,
    transfer: info(transfer),
    ...overrides,
});

// A leg waiting for its other side: only its own account is known
const waitingOut = leg({ amount: 2000 }, { id: null, label: 'Transfer', to: null, in_transaction_id: null, waiting: true, amount: 2000 });
const waitingIn = leg(
    { id: 995, direction: 'in', account: rainyDay, amount: 2000 },
    { id: null, label: 'Transfer', from: null, to: rainyDay, out_transaction_id: null, in_transaction_id: 995, waiting: true, amount: 2000 },
);

it('titles a transfer’s row with both accounts', () => {
    expect(transferTitle(leg())).toBe('Everyday → Travel card');
});

it('calls a side you don’t track by that, whichever side it is', () => {
    expect(transferTitle(leg({}, { to: null, in_transaction_id: null, untracked: true, label: 'Transfer' }))).toBe(
        'Everyday → an account you don’t track',
    );
    expect(transferTitle(leg({ id: 992, direction: 'in', account: card }, { from: null, out_transaction_id: null, untracked: true }))).toBe(
        'an account you don’t track → Travel card',
    );
});

// B3: a pasted card payment can leave its paying leg on no account; it's still linked, so it's not untracked
it('reads a leg with no account yet as “No account”, not untracked (B3)', () => {
    expect(transferTitle(leg({}, { from: null }))).toBe('No account → Travel card');
    expect(legTitle(leg({ id: 992, direction: 'in', account: card }, { from: null }))).toBe('Payment from No account');
    expect(transferSummary(leg({}, { from: null }), today)).toBe('2,900.00 from No account to Travel card · 1 Dec');
    expect(deleteHint(leg({}, { from: null }))).toBe(
        'Both sides are removed: the money out of No account and into Travel card. This can’t be undone.',
    );
});

it('titles a waiting leg by the side it has, and asks where it went or came from', () => {
    expect(transferTitle(waitingOut)).toBe('From Everyday');
    expect(transferTitle(waitingIn)).toBe('To Rainy day');
    expect(settleQuestion('out')).toBe('Where did it go?');
    expect(settleQuestion('in')).toBe('Where did it come from?');
});

it('shows the amount with no sign: money moved, nothing spent', () => {
    expect(transferAmount(leg())).toBe('2,900.00');
    expect(transferAmount(leg({ amount: '-2,900.50' }))).toBe('2,900.50');
});

it('reads a leg from its own account’s side on that account’s page', () => {
    expect(legTitle(leg({}, { label: 'Transfer', to: rainyDay }))).toBe('To Rainy day');
    expect(legTitle(leg())).toBe('To Travel card');
    expect(legTitle(leg({ id: 992, direction: 'in', account: card }))).toBe('Payment from Everyday');
    expect(legTitle(leg({ id: 992, direction: 'in', account: rainyDay }, { label: 'Transfer', to: rainyDay }))).toBe('From Everyday');
    expect(legTitle(leg({ id: 992, direction: 'in' }, { label: 'Loan payment' }))).toBe('Payment from Everyday');
    expect(legTitle(leg({}, { to: null, in_transaction_id: null, untracked: true, label: 'Transfer' }))).toBe('To an account you don’t track');
    expect(legTitle(waitingOut)).toBe('Transfer');
});

it('signs a leg by its direction on the account’s page', () => {
    expect(legAmount(leg())).toBe('2,900.00');
    expect(legAmount(leg({ id: 992, direction: 'in' }))).toBe('+2,900.00');
    // An older server without the direction: which side of the transfer it is
    expect(legAmount(leg({ id: 992, direction: undefined }))).toBe('+2,900.00');
});

it('sums up a transfer for its sheet', () => {
    expect(transferSummary(leg(), today)).toBe('2,900.00 from Everyday to Travel card · 1 Dec');
});

it('says what Unlink keeps and Delete takes', () => {
    expect(unlinkHint(info())).toBe('Both stay, as two separate transactions.');
    expect(unlinkHint(info({ in_transaction_id: null, to: null, untracked: true }))).toBe('It stays, as a transaction of its own.');
    expect(deleteHint(leg())).toBe('Both sides are removed: the money out of Everyday and into Travel card. This can’t be undone.');
    expect(deleteHint(leg({}, { in_transaction_id: null, to: null, untracked: true }))).toBe(
        'Its transaction on Everyday is removed. This can’t be undone.',
    );
});

it('asks Needs you where a waiting leg went, or came from', () => {
    expect(waitingTitle(waitingOut)).toBe('Where did 2,000.00 go?');
    expect(waitingTitle(waitingIn)).toBe('Where did 2,000.00 come from?');
    expect(waitingDetail(waitingOut, today)).toBe('Left Everyday on 1 Dec');
    expect(waitingDetail(waitingIn, today)).toBe('Reached Rainy day on 1 Dec');
    expect(waitingDetail({ ...waitingOut, account: null, transfer: { ...waitingOut.transfer, from: null } }, today)).toBe('Went out on 1 Dec');
});

it('counts suggested transfers, and describes a pair', () => {
    const pair = {
        out: {
            id: 1,
            amount: 2000,
            note: null,
            created_at: '2026-12-01',
            direction: 'out',
            account: everyday,
            brand: { id: 4, name: 'NBD', category: null },
        },
        in: {
            id: 2,
            amount: 2000,
            note: null,
            created_at: '2026-12-03',
            direction: 'in',
            account: rainyDay,
            brand: { id: 5, name: 'FAB', category: null },
        },
    } as { out: Transaction; in: Transaction };

    expect(suggestionTitle(1)).toBe('Looks like a transfer');
    expect(suggestionTitle(2)).toBe('Looks like 2 transfers');
    expect(pairDetail(pair, today)).toBe('2,000.00 from Everyday to Rainy day · 1 Dec');
    expect(pairTitle(pair)).toBe('Everyday → Rainy day');
    expect(pairDays(pair, today)).toBe('Out 1 Dec · in 3 Dec');
    expect(pairDays({ ...pair, in: { ...pair.in, created_at: '2026-12-01' } }, today)).toBe('1 Dec');
});

it('tells a leg from a standard transaction', () => {
    expect(isLeg(leg())).toBe(true);
    expect(isLeg({ transfer: null })).toBe(false);
    expect(isLeg({})).toBe(false);
});

it('never counts a leg as spending: it has no category', () => {
    const legRow = { amount: 2900, brand: { id: null, name: 'Transfer', category: null }, direction: 'out' as const };
    const groceries = { amount: 45, brand: { id: 1, name: 'Carrefour', category: { type: 'EXPENSES' } }, direction: 'out' as const };

    expect(daySpent([legRow, groceries])).toBe(45);
});
