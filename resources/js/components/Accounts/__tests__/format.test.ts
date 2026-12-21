import { describe, expect, it } from '@jest/globals';

import {
    accountLine,
    countOf,
    cycleLine,
    dayLabel,
    dayOf,
    deleteSummary,
    dueLabel,
    lastDigits,
    limitLine,
    limitPercentage,
    nextDue,
    ordinal,
    sidebarAmount,
    signedAmount,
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
});
