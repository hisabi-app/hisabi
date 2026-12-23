import { describe, expect, it } from '@jest/globals';

import { signedAmount } from '../format';
import { apportion, netWorthSplit, wholeUnits } from '../netWorthSplit';
import type { Account, AccountGroup, AccountGroupKey, AccountsIndex } from '../types';

const GROUPS: Record<AccountGroupKey, string> = {
    cash: 'Cash and bank',
    cards: 'Cards',
    investments: 'Investments',
    property: 'Property',
    other: 'Other assets',
    loans: 'Loans',
};

const KIND: Record<AccountGroupKey, Account['kind']> = {
    cash: 'current',
    cards: 'credit_card',
    investments: 'investment',
    property: 'property',
    other: 'other',
    loans: 'loan',
};

let nextId = 1;

// An account as GET /api/v1/accounts sends it: shown is held, or owed for a debt (negative when a card is in credit)
const account = (group: AccountGroupKey, shown: number, overrides: Partial<Account> = {}): Account => {
    const isDebt = group === 'cards' || group === 'loans';

    return {
        id: nextId++,
        name: `${GROUPS[group]} ${nextId}`,
        kind: KIND[group],
        group,
        currency: 'AED',
        numbers: [],
        is_debt: isDebt,
        valued_by_hand: false,
        balance: isDebt ? -shown : shown,
        shown,
        balance_main: shown,
        rate: 1,
        credit_limit: null,
        available: null,
        statement_day: null,
        due_day: null,
        exclude_from_totals: false,
        closed_on: null,
        position: 0,
        has_checks: true,
        ...overrides,
    };
};

// The page's data with net worth added up the way the server does: open, counted accounts with a rate, debts negative
const index = (...accounts: Account[]): AccountsIndex => {
    const groups: AccountGroup[] = (Object.keys(GROUPS) as AccountGroupKey[])
        .map((key) => ({ key, label: GROUPS[key], total: 0, accounts: accounts.filter((member) => member.group === key) }))
        .filter((group) => group.accounts.length > 0);
    const counted = accounts.filter((member) => !member.exclude_from_totals && !member.closed_on && member.balance_main != null);
    const netWorth = counted.reduce((sum, member) => sum + (member.is_debt ? -member.balance_main! : member.balance_main!), 0);

    return { currency: 'AED', net_worth: Math.round(netWorth * 1000) / 1000, groups, closed: [] };
};

const parts = (side: { segments: { group: AccountGroupKey; shown: number }[] } | null) =>
    side?.segments.map((segment) => [segment.group, segment.shown]) ?? null;

describe('netWorthSplit', () => {
    it('puts what accounts hold under have and what they owe under owe, a part per group in the page’s order', () => {
        const split = netWorthSplit(
            index(
                account('cash', 12400),
                account('cash', 3600),
                account('investments', 98000),
                account('property', 900000),
                account('cards', 3240),
                account('cards', 760),
                account('loans', 640000),
            ),
            'AED',
        );

        expect(parts(split!.have)).toEqual([
            ['cash', 16000],
            ['investments', 98000],
            ['property', 900000],
        ]);
        expect(parts(split!.owe)).toEqual([
            ['cards', 4000],
            ['loans', 640000],
        ]);
        expect(split!.have!.total).toBe(1014000);
        expect(split!.owe!.total).toBe(644000);
        expect(split!.net).toBe(370000);
        expect(split!.scale).toBe(1014000);
    });

    it('counts other assets as held, a part of their own after property and before what loans owe', () => {
        const split = netWorthSplit(
            index(account('cash', 4000), account('property', 900000), account('other', 12000), account('other', 5000), account('loans', 600000)),
            'AED',
        );

        expect(parts(split!.have)).toEqual([
            ['cash', 4000],
            ['property', 900000],
            ['other', 17000],
        ]);
        expect(split!.have!.segments.find((segment) => segment.group === 'other')!.label).toBe('Other assets');
        expect(parts(split!.owe)).toEqual([['loans', 600000]]);
        expect(split!.net).toBe(321000);
    });

    it('goes by the sign of each balance: an overdrawn account is owed, a card in credit is held', () => {
        const split = netWorthSplit(index(account('cash', 5000), account('cash', -1200), account('cards', -300), account('cards', 2000)), 'AED');

        expect(parts(split!.have)).toEqual([
            ['cash', 5000],
            ['cards', 300],
        ]);
        expect(parts(split!.owe)).toEqual([
            ['cash', 1200],
            ['cards', 2000],
        ]);
        expect(split!.net).toBe(2100);
    });

    it('adds up to the headline exactly, whatever the rounding', () => {
        // Rounded one by one, the parts would come to 1,001 + 2,000 − 500 − 700 = 1,801, a unit past the headline's 1,800
        const data = index(account('cash', 1000.5), account('investments', 2000.3), account('cards', 500.4), account('loans', 700.2));
        const split = netWorthSplit(data, 'AED')!;
        const shownParts = (side: typeof split.have) => side!.segments.reduce((sum, segment) => sum + segment.shown, 0);

        expect(split.net).toBe(1800);
        expect(split.net).toBe(wholeUnits(data.net_worth));
        // Each total the nearest whole unit to what it really is (3,000.80 and 1,200.60)
        expect(split.have!.total).toBe(3001);
        expect(split.owe!.total).toBe(1201);
        expect(split.have!.total - split.owe!.total).toBe(split.net);
        expect(shownParts(split.have)).toBe(split.have!.total);
        expect(shownParts(split.owe)).toBe(split.owe!.total);
        // As the page writes it: the net worth line reads exactly what the headline does
        expect(signedAmount(split.net)).toBe(signedAmount(data.net_worth));
    });

    it('adds up to the headline for any balances, to the cent', () => {
        // A small fixed generator, so a failure can be run again
        let seed = 7;
        const random = () => ((seed = (seed * 16807) % 2147483647) - 1) / 2147483646;
        const keys = Object.keys(GROUPS) as AccountGroupKey[];

        for (let run = 0; run < 300; run++) {
            const accounts = Array.from({ length: 2 + Math.floor(random() * 6) }, () =>
                account(keys[Math.floor(random() * keys.length)], Math.round((random() * 200000 - 40000) * 100) / 100),
            );
            const data = index(...accounts);
            const split = netWorthSplit(data, 'AED');

            if (!split) continue;

            const sides = [split.have, split.owe].filter((side) => side !== null);

            expect((split.have?.total ?? 0) - (split.owe?.total ?? 0)).toBe(split.net);
            expect(signedAmount(split.net)).toBe(signedAmount(data.net_worth));
            sides.forEach((side) => expect(side.segments.reduce((sum, segment) => sum + segment.shown, 0)).toBe(side.total));
        }
    });

    it('adds up for a net worth below zero too', () => {
        const data = index(account('cash', 2400.4), account('cards', 900.45), account('loans', 41000.6));
        const split = netWorthSplit(data, 'AED')!;

        expect(split.net).toBe(-39501);
        expect(split.have!.total - split.owe!.total).toBe(split.net);
        expect(signedAmount(split.net)).toBe(signedAmount(data.net_worth));
        expect(split.scale).toBe(split.owe!.total);
    });

    it('leaves out what net worth leaves out: accounts excluded from totals, without a rate, or closed', () => {
        const data = index(
            account('cash', 8000),
            account('loans', 20000),
            account('cash', 500, { exclude_from_totals: true }),
            account('investments', 18400, { currency: 'KWD', balance_main: null, rate: null }),
            account('property', 750000, { exclude_from_totals: true }),
            account('cards', 900, { closed_on: '2026-11-30' }),
        );
        const split = netWorthSplit(data, 'AED')!;

        expect(parts(split.have)).toEqual([['cash', 8000]]);
        expect(parts(split.owe)).toEqual([['loans', 20000]]);
        expect(split.net).toBe(-12000);
        expect(data.net_worth).toBe(-12000);
    });

    it('counts an account in another currency at what it comes to in the app’s', () => {
        const split = netWorthSplit(
            index(account('cash', 3000), account('investments', 10000, { currency: 'USD', balance_main: 36725, rate: 3.6725 })),
            'AED',
        )!;

        expect(parts(split.have)).toEqual([
            ['cash', 3000],
            ['investments', 36725],
        ]);
    });

    it('splits nothing with one part overall, or none', () => {
        expect(netWorthSplit(index(account('cash', 4000), account('cash', 2500)), 'AED')).toBeNull();
        expect(netWorthSplit(index(account('cash', 4000), account('investments', 900, { exclude_from_totals: true })), 'AED')).toBeNull();
        expect(netWorthSplit(index(account('loans', 30000)), 'AED')).toBeNull();
        expect(netWorthSplit(index(), 'AED')).toBeNull();
    });

    it('leaves out a part that rounds to nothing, rather than writing a 0', () => {
        expect(netWorthSplit(index(account('cash', 4000), account('cards', 0.2)), 'AED')).toBeNull();
    });

    it('splits debts alone, with no have bar', () => {
        const split = netWorthSplit(index(account('cards', 1200), account('loans', 30000)), 'AED')!;

        expect(split.have).toBeNull();
        expect(parts(split.owe)).toEqual([
            ['cards', 1200],
            ['loans', 30000],
        ]);
        expect(split.net).toBe(-31200);
    });

    it('splits nothing when the parts don’t come to the headline', () => {
        const data = { ...index(account('cash', 4000), account('loans', 1000)), net_worth: 2500 };

        expect(netWorthSplit(data, 'AED')).toBeNull();
    });
});

describe('apportion', () => {
    it('rounds parts to whole units that add up to the target, none off by a unit or more', () => {
        const values = [1000.5, 2000.5, -500.5, -700.5];
        const whole = apportion(values, 1800);

        expect(whole.reduce((sum, part) => sum + part, 0)).toBe(1800);
        whole.forEach((part, i) => expect(Math.abs(part - values[i])).toBeLessThan(1));
    });

    it('never turns a part the other way', () => {
        expect(apportion([0.3, -0.3, 5], 5)).toEqual([0, 0, 5]);
    });
});
