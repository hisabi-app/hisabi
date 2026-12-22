import { changeTransactionsAccount, createTransaction, getTransactions, updateTransaction } from '../transactions';
import { addAccountNumber } from '../accounts';

const sent = () => JSON.parse(global.fetch.mock.calls[0][1].body);

describe('transactions on accounts', () => {
    beforeEach(() => {
        global.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => ({ data: [{ id: 1 }], transaction: { id: 1 } }) });
    });

    afterEach(() => {
        delete global.fetch;
        jest.restoreAllMocks();
    });

    it('sends the direction and account of a new transaction, and "No account" as null', async () => {
        await createTransaction({ amount: 120, brandId: 10, createdAt: '2026-12-03', note: '', direction: 'in', accountId: null });

        expect(sent()).toEqual({ amount: 120, brand_id: 10, created_at: '2026-12-03', note: '', direction: 'in', account_id: null });
    });

    it('leaves out what an edit didn’t change', async () => {
        await updateTransaction({ id: 5, amount: 120, brandId: 10, createdAt: '2026-12-03', note: '' });

        expect(sent()).toEqual({ amount: 120, brand_id: 10, created_at: '2026-12-03', note: '' });
    });

    it('moves many to an account and returns the changed rows', async () => {
        const rows = await changeTransactionsAccount([1, 2], 7);

        expect(global.fetch.mock.calls[0][0]).toBe('/api/v1/transactions/account');
        expect(global.fetch.mock.calls[0][1].method).toBe('PUT');
        expect(sent()).toEqual({ ids: [1, 2], account_id: 7 });
        expect(rows).toEqual([{ id: 1 }]);
    });

    it('filters by account, or by none', async () => {
        global.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => ({ data: [], paginatorInfo: {} }) });

        await getTransactions(1, '', { accountId: 'none' });

        expect(new URL(global.fetch.mock.calls[0][0], 'http://localhost').searchParams.get('filter[account_id]')).toBe('none');
    });

    it('adds a number to an account', async () => {
        await addAccountNumber(3, '1234');

        expect(global.fetch.mock.calls[0][0]).toBe('/api/v1/accounts/3/numbers');
        expect(sent()).toEqual({ number: '1234' });
    });
});
