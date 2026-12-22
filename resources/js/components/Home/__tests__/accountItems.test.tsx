import { expect, it, jest } from '@jest/globals';
import * as React from 'react';

import {
    dueSoonItems,
    newNumberDetail,
    newNumberItems,
    noAccountItem,
    noRateItems,
    offByItems,
    RATES_HREF,
    withoutAccountTitle,
} from '../accountItems';
import type { DueSoon, NewNumber, OffBy } from '../types';

// The tiles are JSX built for Vite's automatic runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

const today = new Date(2026, 11, 22);

const number = (overrides: Partial<NewNumber> = {}): NewNumber => ({
    number: '1234',
    transactions: 1,
    brand: 'Carrefour',
    created_at: '2026-12-03',
    ...overrides,
});

it('names one new card by its number and where it was used', () => {
    const onChoose = jest.fn();
    const [item] = newNumberItems({ count: 1, items: [number()] }, onChoose, today);

    expect(item.title).toBe('New card ending 1234');
    expect(item.detail).toBe('Used at Carrefour · 3 Dec');
    expect(item.action).toBe('Choose account');

    item.onAction();
    expect(onChoose).toHaveBeenCalledWith(number());
});

it('counts a number’s transactions when there’s more than one', () => {
    expect(newNumberDetail(number({ transactions: 3 }), today)).toBe('3 transactions · latest 3 Dec');
    expect(newNumberDetail(number({ transactions: 1200, created_at: '2025-11-30' }), today)).toBe('1,200 transactions · latest 30 Nov 2025');
    expect(newNumberDetail(number({ brand: null }), today)).toBe('Used on 3 Dec');
});

it('gives each of up to three numbers its own item', () => {
    const items = newNumberItems({ count: 3, items: [number(), number({ number: '5678' }), number({ number: '9012' })] }, jest.fn(), today);

    expect(items.map((item) => item.title)).toEqual(['New card ending 1234', 'New card ending 5678', 'New card ending 9012']);
});

it('folds more than three into one item that starts with the newest', () => {
    const onChoose = jest.fn();
    const items = newNumberItems(
        { count: 5, items: ['1234', '5678', '9012', '3456', '7890'].map((value) => number({ number: value })) },
        onChoose,
        today,
    );

    expect(items).toHaveLength(1);
    expect(items[0].title).toBe('5 new card numbers');
    expect(items[0].detail).toBe('Ending 1234, 5678, 9012');

    items[0].onAction();
    expect(onChoose).toHaveBeenCalledWith(number());
});

it('shows nothing without new numbers, or from an older server', () => {
    expect(newNumberItems({ count: 0, items: [] }, jest.fn())).toEqual([]);
    expect(newNumberItems(undefined, jest.fn())).toEqual([]);
});

it('says how many transactions have no account, and where to choose', () => {
    const onChoose = jest.fn();
    const [item] = noAccountItem(12, onChoose);

    expect(item.title).toBe('12 transactions without an account');
    expect(item.detail).toBe('Choose where each one is');
    expect(item.action).toBe('Choose');
    expect(withoutAccountTitle(1)).toBe('1 transaction without an account');
    expect(noAccountItem(0, onChoose)).toEqual([]);
    expect(noAccountItem(undefined, onChoose)).toEqual([]);
});

const travelCard = { id: 5, name: 'Travel card', kind: 'credit_card' as const };
const everyday = { id: 3, name: 'Everyday', kind: 'current' as const };

const dueSoon = (overrides: Partial<DueSoon> = {}): DueSoon => ({ account: travelCard, amount: 2960, on: '2026-12-26', ...overrides });

const offBy = (overrides: Partial<OffBy> = {}): OffBy => ({
    account: everyday,
    check_id: 12,
    day: '2026-12-03',
    bank: 12410,
    app: 12433.4,
    difference: -23.4,
    ...overrides,
});

it('says when a card is due and what’s left to pay, and sees the card', () => {
    const onSee = jest.fn();
    const [item] = dueSoonItems({ count: 1, items: [dueSoon()] }, onSee, today);

    expect(item.title).toBe('Travel card due in 4 days');
    expect(item.detail).toBe('2,960.00 by 26 Dec');
    expect(item.action).toBe('See');

    item.onAction();
    expect(onSee).toHaveBeenCalledWith(dueSoon());
});

it('says a card due today or tomorrow in those words, past the year’s end without the year', () => {
    const items = dueSoonItems(
        { count: 2, items: [dueSoon({ on: '2026-12-22' }), dueSoon({ account: { ...travelCard, id: 6, name: 'Gold card' }, on: '2026-12-23' })] },
        jest.fn(),
        today,
    );

    expect(items.map((item) => item.title)).toEqual(['Travel card due today', 'Gold card due tomorrow']);
    expect(dueSoonItems({ count: 1, items: [dueSoon({ on: '2027-01-05' })] }, jest.fn(), new Date(2027, 0, 1))[0].detail).toBe('2,960.00 by 5 Jan');
});

it('says how far off an account is and what the bank said, and reviews that check', () => {
    const onReview = jest.fn();
    const [item] = offByItems({ count: 1, items: [offBy()] }, onReview, today);

    expect(item.title).toBe('Everyday is off by 23.40');
    expect(item.detail).toBe('The bank said 12,410.00 on 3 Dec');
    expect(item.action).toBe('Review');
    // Off the other way reads the same
    expect(offByItems({ count: 1, items: [offBy({ difference: 1250 })] }, jest.fn(), today)[0].title).toBe('Everyday is off by 1,250.00');

    item.onAction();
    expect(onReview).toHaveBeenCalledWith(offBy());
});

it('gives each account its own item, keyed by its check so a new gap is a new item', () => {
    const items = offByItems({ count: 2, items: [offBy(), offBy({ account: travelCard, check_id: 40, bank: 3240 })] }, jest.fn(), today);

    expect(items.map((item) => item.key)).toEqual(['off-by-3-12', 'off-by-5-40']);
    expect(items[1].detail).toBe('The bank said 3,240.00 on 3 Dec');
});

it('shows no due or off items without any, or from an older server', () => {
    expect(dueSoonItems({ count: 0, items: [] }, jest.fn())).toEqual([]);
    expect(dueSoonItems(undefined, jest.fn())).toEqual([]);
    expect(offByItems({ count: 0, items: [] }, jest.fn())).toEqual([]);
    expect(offByItems(undefined, jest.fn())).toEqual([]);
});

it('asks for a rate for each currency that has none, so its accounts count in net worth', () => {
    const onSet = jest.fn();
    const items = noRateItems({ count: 2, items: [{ currency: 'KWD' }, { currency: 'EGP' }] }, onSet);

    expect(items.map((item) => item.title)).toEqual(['No rate for KWD', 'No rate for EGP']);
    expect(items[0].detail).toBe('Type one so its accounts count in net worth');
    expect(items[0].action).toBe('Set');
    expect(items[0].key).toBe('no-rate-KWD');

    items[0].onAction();
    expect(onSet).toHaveBeenCalledWith({ currency: 'KWD' });
    // Set opens Settings at its exchange rates
    expect(RATES_HREF).toBe('/settings#rates');
});

it('asks for no rate when every currency has one, or from an older server', () => {
    expect(noRateItems({ count: 0, items: [] }, jest.fn())).toEqual([]);
    expect(noRateItems(undefined, jest.fn())).toEqual([]);
});
