import { expect, it } from '@jest/globals';
import { daySpent } from '../transactions';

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
