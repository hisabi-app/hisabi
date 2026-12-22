import { expect, it } from '@jest/globals';
import { daySpent, isMoneyIn, rowAmount, rowLine } from '../transactions';

const item = (amount: number, category: { type: string } | null, brandId: number | null = 1) => ({
    amount,
    brand: { id: brandId, name: 'Sample Brand', category },
});

it('daySpent sums only EXPENSES rows', () => {
    const expense = item(45, { type: 'EXPENSES' });
    const brandlessIncome = item(15000, null, null);

    expect(daySpent([expense, brandlessIncome])).toBe(45);
});

it('daySpent ignores a brand with no category', () => {
    const uncategorized = item(120, null);

    expect(daySpent([uncategorized])).toBe(0);
});

it('daySpent ignores INCOME rows', () => {
    const salary = item(15000, { type: 'INCOME' });

    expect(daySpent([salary])).toBe(0);
});

it('reads money in from the direction, so a refund on a spending brand shows a plus', () => {
    const refund = { ...item(120, { type: 'EXPENSES' }), direction: 'in' as const };

    expect(isMoneyIn(refund)).toBe(true);
    expect(rowAmount(refund)).toBe('+120.00');
});

it('leaves the plus off money that went out, even on an income brand', () => {
    const returned = { ...item(500, { type: 'INCOME' }), direction: 'out' as const };

    expect(isMoneyIn(returned)).toBe(false);
    expect(rowAmount(returned)).toBe('500.00');
});

it('falls back to the category without a direction, as before accounts', () => {
    expect(rowAmount(item(15000, { type: 'INCOME' }))).toBe('+15,000.00');
    expect(rowAmount(item(45.5, { type: 'EXPENSES' }))).toBe('45.50');
    expect(rowAmount(item(45.5, null, null))).toBe('45.50');
});

it('never writes a plus before a minus', () => {
    expect(rowAmount({ ...item(-30, { type: 'EXPENSES' }), direction: 'in' as const })).toBe('-30.00');
});

it('joins only the parts a row has', () => {
    expect(rowLine('Groceries', 'Everyday', '3 Dec')).toBe('Groceries · Everyday · 3 Dec');
    expect(rowLine('Groceries', null, '3 Dec')).toBe('Groceries · 3 Dec');
    expect(rowLine(undefined, false, '3 Dec')).toBe('3 Dec');
});
