import { describe, expect, it } from '@jest/globals';

import {
    accountHref,
    accountLead,
    accountLine,
    checkFromSearch,
    checkHref,
    checkStateText,
    countOf,
    cycleLine,
    dayLabel,
    dayOf,
    deleteSummary,
    dueBy,
    dueIn,
    dueLabel,
    dueLine,
    lacksRate,
    lastDigits,
    limitLine,
    limitPercentage,
    nextDue,
    offBy,
    mainValueLine,
    ordinal,
    shownInMain,
    sidebarAmount,
    sidebarFigure,
    signedAmount,
    statusText,
} from '../format';
import { balanceWord, hasNumbers, kindLook } from '../kinds';

const account = (overrides = {}) => ({
    kind: 'current' as const,
    numbers: ['5678', '2468'],
    due_day: null,
    closed_on: null,
    exclude_from_totals: false,
    ...overrides,
});

describe('account words and figures', () => {
    it('writes days of the month as ordinals', () => {
        expect([1, 2, 3, 4, 11, 12, 13, 21, 22, 23, 24, 30, 31].map(ordinal)).toEqual([
            '1st',
            '2nd',
            '3rd',
            '4th',
            '11th',
            '12th',
            '13th',
            '21st',
            '22nd',
            '23rd',
            '24th',
            '30th',
            '31st',
        ]);
    });

    it('finds the next due date, this month or the next, on the month’s last day when it is shorter', () => {
        expect(nextDue(5, new Date(2026, 11, 22))).toEqual(new Date(2027, 0, 5));
        expect(nextDue(25, new Date(2026, 11, 22))).toEqual(new Date(2026, 11, 25));
        expect(nextDue(22, new Date(2026, 11, 22, 18, 30))).toEqual(new Date(2026, 11, 22));
        expect(nextDue(31, new Date(2027, 1, 10))).toEqual(new Date(2027, 1, 28));
        expect(dueLabel(5, new Date(2026, 11, 22))).toBe('Due 5 Jan');
    });

    it('reads the day as the server wrote it, whatever the browser’s zone', () => {
        expect(dayOf('2026-12-03T23:59:59Z')).toEqual(new Date(2026, 11, 3));
        expect(dayLabel('2026-12-03T23:59:59Z', new Date(2026, 11, 22))).toBe('3 Dec');
        expect(dayLabel('2025-12-03', new Date(2026, 11, 22))).toBe('3 Dec 2025');
    });

    it('puts a real minus on amounts below zero, and none on a zero that rounds', () => {
        expect(signedAmount(12410, 2)).toBe('12,410.00');
        expect(signedAmount(-120.5, 2)).toBe('−120.50');
        expect(signedAmount(-0.4)).toBe('0');
    });

    it('shows the sidebar balance in whole units, debts with a minus', () => {
        expect(sidebarAmount(12410.4, false)).toBe('12,410');
        expect(sidebarAmount(3240, true)).toBe('−3,240');
        // A card paid past zero holds money for you
        expect(sidebarAmount(-50, true)).toBe('50');
        expect(sidebarAmount(-80, false)).toBe('−80');
    });

    it('says the first number, a due date or nothing under an account’s name', () => {
        const today = new Date(2026, 11, 22);

        expect(lastDigits(['5678', '2468'])).toBe('••5678');
        expect(lastDigits([])).toBeNull();
        expect(accountLine(account(), today)).toBe('••5678');
        expect(accountLine(account({ kind: 'credit_card', numbers: ['9081'], due_day: 5 }), today)).toBe('Due 5 Jan');
        expect(accountLine(account({ kind: 'credit_card', numbers: ['9081'] }), today)).toBe('••9081');
        expect(accountLine(account({ kind: 'property', numbers: [] }), today)).toBe('');
        expect(accountLine(account({ exclude_from_totals: true }), today)).toBe('••5678 · Not in net worth');
        expect(accountLine(account({ closed_on: '2026-12-01' }), today)).toBe('Closed 1 Dec');
    });

    it('says what is left of a card’s limit, or how far past it', () => {
        expect(limitLine(16760, 20000)).toBe('16,760 of 20,000 available');
        expect(limitLine(-240, 20000)).toBe('Over the limit by 240.00');
        expect(limitPercentage(16760, 20000)).toBeCloseTo(83.8);
        expect(limitPercentage(-240, 20000)).toBe(0);
    });

    it('says a card’s statement and due days', () => {
        expect(cycleLine(24, 5)).toBe('Statement on the 24th · due on the 5th');
        expect(cycleLine(24, null)).toBe('Statement on the 24th');
        expect(cycleLine(null, 5)).toBe('Due on the 5th');
        expect(cycleLine(null, null)).toBeNull();
    });

    it('counts with the right word', () => {
        expect(countOf(1, 'closed account', 'closed accounts')).toBe('1 closed account');
        expect(countOf(1732, 'earlier transaction', 'earlier transactions')).toBe('1,732 earlier transactions');
    });

    it('says what a delete changes', () => {
        expect(deleteSummary({ transactions: 120, checks: 3 })).toBe(
            '120 transactions will lose their account and stay in Transactions. Its 3 balance checks go.',
        );
        expect(deleteSummary({ transactions: 1, checks: 1 })).toBe(
            '1 transaction will lose its account and stay in Transactions. Its balance check goes.',
        );
        expect(deleteSummary({ transactions: 0, checks: 0 })).toBe('Nothing else changes.');
        expect(deleteSummary()).toMatch(/lose their account/);
    });

    it('names each kind and what its balance is called', () => {
        expect(kindLook('credit_card').label).toBe('Credit card');
        expect(balanceWord('loan')).toBe('Owed');
        expect(balanceWord('property')).toBe('Value');
        expect(balanceWord('savings')).toBe('Balance');
        expect(hasNumbers('cash')).toBe(true);
        expect(hasNumbers('investment')).toBe(false);
    });

    it('says whether the account matches the bank, in words', () => {
        const today = new Date(2026, 11, 22);

        expect(offBy(-23.4)).toBe('Off by 23.40');
        expect(offBy(1250)).toBe('Off by 1,250.00');
        expect(statusText({ state: 'matches', day: '2026-12-03', difference: null }, today)).toBe('Matches the bank on 3 Dec');
        expect(statusText({ state: 'off', day: '2026-12-03', difference: -23.4 }, today)).toBe('Off by 23.40 since 3 Dec');
        expect(statusText({ state: 'off', day: '2025-11-30', difference: 5 }, today)).toBe('Off by 5.00 since 30 Nov 2025');
        expect(statusText({ state: 'none', day: null, difference: null }, today)).toBeNull();
        // From an older server
        expect(statusText(undefined, today)).toBeNull();
    });

    it('says what a check found', () => {
        expect(checkStateText('matches', 0)).toBe('Matches');
        expect(checkStateText('off', 23.4)).toBe('Off by 23.40');
        expect(checkStateText('accepted', -23.4)).toBe('Marked right');
        // Nothing before it to compare, or an older server
        expect(checkStateText(null, null)).toBeNull();
        expect(checkStateText(undefined, undefined)).toBeNull();
    });

    it('says what a card owes and when, without the year it never needs', () => {
        const due = { amount: 2960, on: '2027-01-05' };

        expect(dueLine(due)).toBe('2,960.00 due 5 Jan');
        expect(dueBy(due)).toBe('2,960.00 by 5 Jan');
        expect(dueIn('2027-01-05', new Date(2027, 0, 1, 21, 15))).toBe('due in 4 days');
        expect(dueIn('2027-01-05', new Date(2027, 0, 4))).toBe('due tomorrow');
        expect(dueIn('2027-01-05', new Date(2027, 0, 5, 23, 0))).toBe('due today');
    });

    it('opens an account at a check, and reads it back', () => {
        expect(checkHref(3, 12)).toBe('/accounts/3?check=12');
        expect(checkFromSearch('?check=12')).toBe(12);
        expect(checkFromSearch('?check=abc')).toBeNull();
        expect(checkFromSearch('')).toBeNull();
    });

    it('leads an account’s line with a gap, then a payment due soon, before its due day or number', () => {
        const today = new Date(2026, 11, 22);
        const off = { difference: -23.4, day: '2026-12-03', check_id: 12 };
        const due = { amount: 2960, on: '2027-01-05' };
        const card = account({ kind: 'credit_card', numbers: ['9081'], due_day: 5 });

        expect(accountLine(account({ off_by: off }), today)).toBe('Off by 23.40');
        expect(accountLead(account({ off_by: off }), today)).toEqual({ text: 'Off by 23.40', warning: true });
        expect(accountLine({ ...card, off_by: off, due }, today)).toBe('Off by 23.40');
        expect(accountLead({ ...card, due }, today)).toEqual({ text: '2,960.00 due 5 Jan', warning: false });
        expect(accountLine({ ...card, off_by: null, due: null }, today)).toBe('Due 5 Jan');
        expect(accountLine(account({ off_by: off, exclude_from_totals: true }), today)).toBe('Off by 23.40 · Not in net worth');
        expect(accountLine(account({ closed_on: '2026-12-01', off_by: off }), today)).toBe('Closed 1 Dec');
        expect(accountLead(account({ kind: 'property', numbers: [] }), today)).toBeNull();
    });

    it('opens an account that’s off at its check', () => {
        expect(accountHref({ id: 3, off_by: { difference: -23.4, day: '2026-12-03', check_id: 12 } })).toBe('/accounts/3?check=12');
        expect(accountHref({ id: 3, off_by: null })).toBe('/accounts/3');
        expect(accountHref({ id: 3 })).toBe('/accounts/3');
    });

    describe('an account in another currency', () => {
        const usd = { shown: 18400, currency: 'USD', rate: 3.6725, balance_main: 67574 };
        const kwd = { shown: 1250, currency: 'KWD', rate: null, balance_main: null };

        it('is worth its balance in the app’s currency: the server’s figure, else at today’s rate', () => {
            expect(shownInMain(usd, 'AED')).toBe(67574);
            expect(shownInMain({ ...usd, balance_main: undefined }, 'AED')).toBeCloseTo(67574, 2);
            // One in the app's currency (or without one) is itself
            expect(shownInMain({ shown: 12410, currency: 'AED' }, 'AED')).toBe(12410);
            expect(shownInMain({ shown: 12410 }, 'AED')).toBe(12410);
            // With no rate at all it isn't worth a guess
            expect(shownInMain(kwd, 'AED')).toBeNull();
        });

        it('lacks a rate only when the server says there’s none', () => {
            expect(lacksRate(kwd, 'AED')).toBe(true);
            expect(lacksRate(usd, 'AED')).toBe(false);
            expect(lacksRate({ shown: 10, currency: 'AED', rate: null }, 'AED')).toBe(false);
            // An older server that says nothing about rates
            expect(lacksRate({ shown: 10, currency: 'USD' }, 'AED')).toBe(false);
        });

        it('shows the sidebar’s whole number in the app’s currency, so the list adds up', () => {
            expect(sidebarFigure({ ...usd, is_debt: false }, 'AED')).toEqual({ text: '67,574', currency: null });
            expect(sidebarFigure({ shown: 3240, currency: 'USD', rate: 3.6725, balance_main: 11898.9, is_debt: true }, 'AED')).toEqual({
                text: '−11,899',
                currency: null,
            });
            // With no rate yet, its own amount, with its code so it isn't read as the app's
            expect(sidebarFigure({ ...kwd, is_debt: false }, 'AED')).toEqual({ text: '1,250', currency: 'KWD' });
            expect(sidebarFigure({ shown: 12410.4, currency: 'AED', is_debt: false }, 'AED')).toEqual({ text: '12,410', currency: null });
        });

        it('says what it comes to in the app’s currency under its own amount', () => {
            expect(mainValueLine(usd, 'AED')).toBe('AED 67,574.00');
            expect(mainValueLine({ ...usd, balance_main: -120.5 }, 'AED')).toBe('AED −120.50');
            expect(mainValueLine(kwd, 'AED')).toBe('No rate yet');
            expect(mainValueLine({ shown: 12410, currency: 'AED' }, 'AED')).toBeNull();
        });
    });
});
