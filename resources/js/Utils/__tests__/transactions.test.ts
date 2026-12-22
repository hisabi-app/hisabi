import { expect, it } from '@jest/globals';
import { daySpent, isMoneyIn, rowAmount, rowCurrency, rowLine } from '../transactions';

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

it('daySpent nets a refund stored negative against the spending it offsets (B5)', () => {
    const purchase = item(100, { type: 'EXPENSES' });
    const refund = { ...item(-45, { type: 'EXPENSES' }), direction: 'out' as const };

    expect(daySpent([purchase, refund])).toBe(55);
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

it('reads a refund stored negative (B5) as money in, shown positive', () => {
    const refund = { ...item(-45, { type: 'EXPENSES' }), direction: 'out' as const };

    expect(isMoneyIn(refund)).toBe(true);
    expect(rowAmount(refund)).toBe('+45.00');
});

it('reads an expense at an income brand (the mirror) as money out, shown positive', () => {
    const correction = { ...item(-500, { type: 'INCOME' }), direction: 'in' as const };

    expect(isMoneyIn(correction)).toBe(false);
    expect(rowAmount(correction)).toBe('500.00');
});

it('joins only the parts a row has', () => {
    expect(rowLine('Groceries', 'Everyday', '3 Dec')).toBe('Groceries · Everyday · 3 Dec');
    expect(rowLine('Groceries', null, '3 Dec')).toBe('Groceries · 3 Dec');
    expect(rowLine(undefined, false, '3 Dec')).toBe('3 Dec');
});

it('daySpent adds up in the app’s currency where the server sends it, as the Ledger does', () => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    // 45 USD is 165.26 AED; one with no rate yet counts nothing, as in the totals
    const inDollars = { ...item(45, { type: 'EXPENSES' }), base_amount: 165.26 };
    const noRate = { ...item(10, { type: 'EXPENSES' }), base_amount: null };

    expect(daySpent([item(100, { type: 'EXPENSES' }), inDollars, noRate])).toBeCloseTo(265.26, 2);
});

it('names a row’s currency only when its account is in another one than the app’s', () => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';

    expect(rowCurrency({ account: { currency: 'USD' } })).toBe('USD');
    expect(rowCurrency({ account: { currency: 'AED' } })).toBeNull();
    expect(rowCurrency({ account: null })).toBeNull();
    expect(rowCurrency({})).toBeNull();
});
