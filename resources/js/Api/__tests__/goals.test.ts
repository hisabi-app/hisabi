import { afterEach, beforeEach, expect, it, jest } from '@jest/globals';

import { createGoal, getGoalBalance, updateGoal } from '../goals';

const fetchMock = jest.fn<typeof fetch>();
const body = (index: number) => JSON.parse(String(fetchMock.mock.calls[index][1]?.body));

beforeEach(() => {
    fetchMock.mockResolvedValue({ ok: true, json: async () => ({ goal: { id: 1 } }) } as Response);
    global.fetch = fetchMock;
});

afterEach(() => {
    fetchMock.mockReset();
});

it('sends the accounts a goal adds up, or its categories, never both', async () => {
    await createGoal({ name: 'Rainy day fund', amount: 50000, dueOn: '2027-12-31', accountIds: [6, 8] }, '2026-12-22');
    await createGoal({ name: 'Rainy day fund', amount: 50000, dueOn: '2027-12-31', categoryIds: [2] }, '2026-12-22');
    await updateGoal(1, { name: 'Rainy day fund', amount: 50000, dueOn: '2027-12-31', accountIds: [6] });

    expect(body(0)).toEqual({ name: 'Rainy day fund', amount: 50000, starts_on: '2026-12-22', due_on: '2027-12-31', account_ids: [6, 8] });
    expect(body(1)).toEqual({ name: 'Rainy day fund', amount: 50000, starts_on: '2026-12-22', due_on: '2027-12-31', category_ids: [2] });
    expect(body(2)).toEqual({ name: 'Rainy day fund', amount: 50000, due_on: '2027-12-31', account_ids: [6] });
});

it('asks what the accounts hold, or the categories', async () => {
    fetchMock.mockResolvedValue({ ok: true, json: async () => ({ data: { total: 48000 } }) } as Response);

    expect(await getGoalBalance([6, 8], 'accounts')).toBe(48000);
    expect(await getGoalBalance([2])).toBe(48000);

    expect(fetchMock.mock.calls[0][0]).toBe('/api/v1/goals/balance?account_ids%5B%5D=6&account_ids%5B%5D=8');
    expect(fetchMock.mock.calls[1][0]).toBe('/api/v1/goals/balance?category_ids%5B%5D=2');
});
