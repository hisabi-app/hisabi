import { expect, it } from '@jest/globals';

import {
    accountChoices,
    addTypeOptions,
    brandsFirst,
    defaultAccountId,
    directionOf,
    naturalDirection,
    needsReceived,
    toChoices,
    transferPayload,
    transferReady,
} from '../addByHand';

const groceries = { id: 1, name: 'Groceries', type: 'EXPENSES' };
const salary = { id: 2, name: 'Salary', type: 'INCOME' };

const brands = [
    { id: 10, name: 'Carrefour', category: groceries },
    { id: 11, name: 'Employer', category: salary },
    { id: 12, name: 'New shop', category: null },
    { id: 13, name: 'Spinneys', category: groceries },
];

it('lists the Expense side’s brands first, then the rest in their own order', () => {
    expect(brandsFirst(brands, 'out').map((brand) => brand.name)).toEqual(['Carrefour', 'Spinneys', 'Employer', 'New shop']);
});

it('lists income brands first for Income', () => {
    expect(brandsFirst(brands, 'in').map((brand) => brand.name)).toEqual(['Employer', 'Carrefour', 'New shop', 'Spinneys']);
});

it('lists a brand whose category has no type after the chosen side, never first', () => {
    const untyped = [
        { id: 20, name: 'Mystery', category: { id: 9, name: 'Unknown' } },
        { id: 10, name: 'Carrefour', category: groceries },
        { id: 11, name: 'Employer', category: salary },
    ];

    expect(brandsFirst(untyped, 'out').map((brand) => brand.name)).toEqual(['Carrefour', 'Mystery', 'Employer']);
    expect(brandsFirst(untyped, 'in').map((brand) => brand.name)).toEqual(['Employer', 'Mystery', 'Carrefour']);
});

it('starts on the account last used while it’s still open, else on none', () => {
    const open = [{ id: 3 }, { id: 7 }];

    expect(defaultAccountId(open, 7)).toBe(7);
    // Closed or deleted since
    expect(defaultAccountId(open, 9)).toBeNull();
    expect(defaultAccountId(open, null)).toBeNull();
    expect(defaultAccountId([], undefined)).toBeNull();
});

it('reads a transaction’s direction, or its brand’s side from an older server', () => {
    expect(directionOf({ direction: 'in', brand: { category: groceries } })).toBe('in');
    expect(directionOf({ brand: { category: salary } })).toBe('in');
    expect(directionOf({ brand: { category: groceries } })).toBe('out');
    expect(directionOf({ brand: null })).toBe('out');
    expect(naturalDirection('INCOME')).toBe('in');
    expect(naturalDirection(undefined)).toBe('out');
});

it('flips a negative amount’s direction, a refund stored the shaped way (B5)', () => {
    // -45/out is a refund: the real direction is in, which the Income/Expense toggle should open on
    expect(directionOf({ direction: 'out', amount: -45, brand: { category: groceries } })).toBe('in');
    expect(directionOf({ direction: 'out', amount: '-45', brand: { category: groceries } })).toBe('in');
    // Unaffected when the amount is positive, or missing entirely
    expect(directionOf({ direction: 'out', amount: 45, brand: { category: groceries } })).toBe('out');
    expect(directionOf({ direction: 'in', brand: { category: salary } })).toBe('in');
});

it('keeps a closed account pickable for the transaction that’s on it', () => {
    const open = [{ id: 3, name: 'Everyday', kind: 'current' as const }];
    const closed = { id: 5, name: 'Old card', kind: 'credit_card' as const };

    expect(accountChoices(open, closed)).toEqual([...open, closed]);
    expect(accountChoices(open, open[0])).toBe(open);
    expect(accountChoices(open, null)).toBe(open);
});

const open = [
    { id: 3, name: 'Everyday', kind: 'current' as const },
    { id: 7, name: 'Travel card', kind: 'credit_card' as const },
];

it('offers Transfer only with two open accounts to move between', () => {
    expect(addTypeOptions(open).map((option) => option.label)).toEqual(['Expense', 'Income', 'Transfer']);
    expect(addTypeOptions(open.slice(0, 1)).map((option) => option.label)).toEqual(['Expense', 'Income']);
    expect(addTypeOptions([]).map((option) => option.label)).toEqual(['Expense', 'Income']);
});

it('never offers From’s account as To', () => {
    expect(toChoices(open, 3).map((account) => account.id)).toEqual([7]);
    expect(toChoices(open, undefined).map((account) => account.id)).toEqual([3, 7]);
});

it('asks what was received only when the money changes currency', () => {
    expect(needsReceived(open, 3, 7, 'AED')).toBe(false);
    expect(
        needsReceived(
            [
                { id: 3, currency: 'AED' },
                { id: 7, currency: 'USD' },
            ],
            3,
            7,
            'AED',
        ),
    ).toBe(true);
    expect(needsReceived([{ id: 3 }, { id: 7, currency: 'AED' }], 3, 7, 'AED')).toBe(false);
    expect(needsReceived([{ id: 3 }, { id: 7, currency: 'USD' }], 3, 7, 'AED')).toBe(true);
    expect(needsReceived(open, 3, undefined, 'AED')).toBe(false);
});

it('is ready with two different accounts, an amount and a day', () => {
    const draft = { fromId: 3, toId: 7, amount: '500', createdAt: '2026-12-20', note: '' };

    expect(transferReady(draft)).toBe(true);
    expect(transferReady({ ...draft, toId: 3 })).toBe(false);
    expect(transferReady({ ...draft, toId: undefined })).toBe(false);
    expect(transferReady({ ...draft, amount: '0' })).toBe(false);
    expect(transferReady({ ...draft, amount: '' })).toBe(false);
    expect(transferReady({ ...draft, createdAt: '' })).toBe(false);
    expect(transferReady({ ...draft, received: '' }, true)).toBe(false);
    expect(transferReady({ ...draft, received: '136.10' }, true)).toBe(true);
});

it('sends today with its time, another day without, and what was received only when asked', () => {
    const draft = { fromId: 3, toId: 7, amount: '500.5', received: '136.25', createdAt: '2026-12-20', note: 'Rent' };

    expect(transferPayload(draft, '2026-12-20', '10:15:00')).toEqual({
        from_account_id: 3,
        to_account_id: 7,
        amount: 500.5,
        created_at: '2026-12-20',
        time: '10:15:00',
        note: 'Rent',
    });
    expect(transferPayload({ ...draft, createdAt: '2026-12-01' }, '2026-12-20', '10:15:00', true)).toEqual({
        from_account_id: 3,
        to_account_id: 7,
        amount: 500.5,
        received_amount: 136.25,
        created_at: '2026-12-01',
        note: 'Rent',
    });
});
