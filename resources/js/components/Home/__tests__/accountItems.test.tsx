import { expect, it, jest } from '@jest/globals';
import * as React from 'react';

import { newNumberDetail, newNumberItems, noAccountItem, withoutAccountTitle } from '../accountItems';
import type { NewNumber } from '../types';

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
