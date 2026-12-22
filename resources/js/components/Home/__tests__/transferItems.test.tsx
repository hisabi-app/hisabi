import { expect, it, jest } from '@jest/globals';
import * as React from 'react';

import type { TransferInfo, TransferPair } from '@/components/Transfers/types';
import { transferSuggestionItems, waitingLegItems } from '../transferItems';
import type { Transaction } from '../types';

// The tiles are JSX built for Vite's automatic runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

const today = new Date(2026, 11, 22);
const everyday = { id: 3, name: 'Everyday', kind: 'current' as const };
const rainyDay = { id: 6, name: 'Rainy day', kind: 'savings' as const };

const row = (overrides: Partial<Transaction> = {}): Transaction => ({
    id: 1,
    amount: 2000,
    note: null,
    created_at: '2026-12-01',
    brand: { id: 4, name: 'NBD transfer', category: null },
    direction: 'out',
    account: everyday,
    transfer: null,
    ...overrides,
});

const pair = (overrides: Partial<TransferPair> = {}): TransferPair => ({
    out: row(),
    in: row({ id: 2, direction: 'in', account: rainyDay, created_at: '2026-12-02', brand: { id: 5, name: 'FAB credit', category: null } }),
    ...overrides,
});

const waitingTransfer = (overrides: Partial<TransferInfo> = {}): TransferInfo => ({
    id: null,
    label: 'Transfer',
    from: everyday,
    to: null,
    out_transaction_id: 1,
    in_transaction_id: null,
    amount: 2000,
    received_amount: 2000,
    waiting: true,
    untracked: false,
    ...overrides,
});

const waitingLeg = (overrides: Partial<Transaction> = {}): Transaction =>
    row({ brand: { id: null, name: 'Transfer', category: null }, transfer: waitingTransfer(), ...overrides });

it('asks about one likely transfer, with its amount, accounts and day', () => {
    const onCheck = jest.fn();
    const pairs = [pair()];
    const [item] = transferSuggestionItems({ count: 1, items: pairs }, onCheck, today);

    expect(item.title).toBe('Looks like a transfer');
    expect(item.detail).toBe('2,000.00 from Everyday to Rainy day · 1 Dec');
    expect(item.action).toBe('Check');

    item.onAction();
    expect(onCheck).toHaveBeenCalledWith(pairs);
});

it('counts every likely transfer in one item, from the total', () => {
    const items = transferSuggestionItems({ count: 12, items: [pair(), pair({ out: row({ id: 7 }) })] }, jest.fn(), today);

    expect(items).toHaveLength(1);
    expect(items[0].title).toBe('Looks like 12 transfers');
});

it('shows no transfer items without any, or from an older server', () => {
    expect(transferSuggestionItems({ count: 0, items: [] }, jest.fn())).toEqual([]);
    expect(transferSuggestionItems(undefined, jest.fn())).toEqual([]);
    expect(waitingLegItems({ count: 0, items: [] }, jest.fn())).toEqual([]);
    expect(waitingLegItems(undefined, jest.fn())).toEqual([]);
});

it('asks where money that left went, and where money that came in came from', () => {
    const onChoose = jest.fn();
    const out = waitingLeg();
    const incoming = waitingLeg({
        id: 9,
        direction: 'in',
        account: rainyDay,
        created_at: '2026-12-03',
        transfer: waitingTransfer({ from: null, to: rainyDay, out_transaction_id: null, in_transaction_id: 9 }),
    });
    const items = waitingLegItems({ count: 2, items: [out, incoming] }, onChoose, today);

    expect(items.map((item) => item.title)).toEqual(['Where did 2,000.00 go?', 'Where did 2,000.00 come from?']);
    expect(items.map((item) => item.detail)).toEqual(['Left Everyday on 1 Dec', 'Reached Rainy day on 3 Dec']);
    expect(items[0].action).toBe('Choose');

    items[1].onAction();
    expect(onChoose).toHaveBeenCalledWith(incoming);
});

it('folds more than three waiting legs into one that starts with the newest', () => {
    const onChoose = jest.fn();
    const legs = [2000, 500, 1200.5, 75].map((value, index) => waitingLeg({ id: index + 1, amount: value }));
    const items = waitingLegItems({ count: 6, items: legs }, onChoose, today);

    expect(items).toHaveLength(1);
    expect(items[0].title).toBe('6 transfers need their other account');
    expect(items[0].detail).toBe('2,000.00, 500.00, 1,200.50');

    items[0].onAction();
    expect(onChoose).toHaveBeenCalledWith(legs[0]);
});
