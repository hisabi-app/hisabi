import {
    createTransfer,
    deleteTransfer,
    dismissTransfer,
    linkTransfer,
    settleLeg,
    transferError,
    TransferRequestError,
    unlinkTransfer,
    updateTransfer,
} from '../transfers';

const call = (index = 0) => ({
    url: global.fetch.mock.calls[index][0],
    method: global.fetch.mock.calls[index][1].method,
    body: global.fetch.mock.calls[index][1].body ? JSON.parse(global.fetch.mock.calls[index][1].body) : undefined,
});

describe('transfers', () => {
    beforeEach(() => {
        global.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => ({ transactions: [{ id: 991 }, { id: 992 }] }) });
    });

    afterEach(() => {
        delete global.fetch;
        jest.restoreAllMocks();
    });

    it('adds, changes, unlinks and deletes a transfer', async () => {
        const input = { from_account_id: 3, to_account_id: 5, amount: 2900, created_at: '2026-12-01', note: '' };

        expect(await createTransfer(input)).toEqual({ transactions: [{ id: 991 }, { id: 992 }] });
        await updateTransfer(12, input);
        await unlinkTransfer(12);
        await deleteTransfer(12);

        expect(call(0)).toEqual({ url: '/api/v1/transfers', method: 'POST', body: input });
        expect(call(1)).toEqual({ url: '/api/v1/transfers/12', method: 'PUT', body: input });
        expect(call(2)).toEqual({ url: '/api/v1/transfers/12/unlink', method: 'POST', body: undefined });
        expect(call(3)).toEqual({ url: '/api/v1/transfers/12', method: 'DELETE', body: undefined });
    });

    it('links a pair, or remembers it isn’t one (an empty 204)', async () => {
        await linkTransfer(1, 2);
        global.fetch.mockResolvedValueOnce({ ok: true, status: 204, json: async () => Promise.reject(new SyntaxError('No body')) });
        expect(await dismissTransfer(7, 8)).toEqual({});

        expect(call(0)).toEqual({ url: '/api/v1/transfers/link', method: 'POST', body: { out_transaction_id: 1, in_transaction_id: 2 } });
        expect(call(1)).toEqual({ url: '/api/v1/transfers/dismiss', method: 'POST', body: { out_transaction_id: 7, in_transaction_id: 8 } });
    });

    it('settles a waiting leg on an account, untracked, or as a brand’s', async () => {
        await settleLeg(991, { account_id: 6 });
        await settleLeg(991, { untracked: true });
        await settleLeg(991, { brand_id: 4 });

        expect(call(0)).toEqual({ url: '/api/v1/transactions/991/settle', method: 'POST', body: { account_id: 6 } });
        expect(call(1).body).toEqual({ untracked: true });
        expect(call(2).body).toEqual({ brand_id: 4 });
    });

    it('carries a refusal’s reasons, and tells the owner the first one', async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: false,
            status: 422,
            json: async () => ({ message: 'The given data was invalid.', errors: { to_account_id: ['Pick another account.'] } }),
        });

        const failure = await createTransfer({}).catch((reason) => reason);

        expect(failure).toBeInstanceOf(TransferRequestError);
        expect(transferError(failure, 'Try again.')).toBe('Pick another account.');
        expect(transferError(new TransferRequestError('Server Error', 500), 'Try again.')).toBe('Try again.');
        expect(transferError(new Error('offline'), 'Try again.')).toBe('Try again.');
    });
});
