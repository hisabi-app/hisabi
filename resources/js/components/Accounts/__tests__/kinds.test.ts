import { describe, expect, it } from '@jest/globals';
import { HandCoinsIcon } from '@phosphor-icons/react';

import { GROUP_COLORS } from '../netWorthSplit';
import { balanceWord, GROUPS, hasDueDay, hasNumbers, isDebtKind, KINDS, kindLook } from '../kinds';

describe('account kinds', () => {
    it('offers Other asset after Property and before Loan, with its hint and icon', () => {
        expect(KINDS.map((look) => look.kind)).toEqual(['current', 'savings', 'cash', 'credit_card', 'investment', 'property', 'other', 'loan']);
        expect(kindLook('other')).toEqual({ kind: 'other', label: 'Other asset', hint: 'Paid ahead, deposits, money lent', icon: HandCoinsIcon });
    });

    it('lists the Other assets group after Property and before Loans, as the server does', () => {
        expect(GROUPS).toEqual([
            { key: 'cash', label: 'Cash and bank' },
            { key: 'cards', label: 'Cards' },
            { key: 'investments', label: 'Investments' },
            { key: 'property', label: 'Property' },
            { key: 'other', label: 'Other assets' },
            { key: 'loans', label: 'Loans' },
        ]);
    });

    it('gives every group its own color in the net worth bars, other assets a quiet teal', () => {
        expect(GROUP_COLORS.other).toBe('bg-cat-teal');
        expect(new Set(GROUPS.map((group) => GROUP_COLORS[group.key])).size).toBe(GROUPS.length);
    });

    it('calls an other asset’s balance its value: it’s held, valued by hand, with no SMS numbers or due day', () => {
        expect(balanceWord('other')).toBe('Value');
        expect(isDebtKind('other')).toBe(false);
        expect(hasNumbers('other')).toBe(false);
        expect(hasDueDay('other')).toBe(false);
    });
});
