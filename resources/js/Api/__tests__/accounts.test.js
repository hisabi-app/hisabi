import { acceptBalanceCheck, accountError, AccountRequestError, addCheckDifference } from '../accounts';

const call = (index = 0) => ({
    url: global.fetch.mock.calls[index][0],
    method: global.fetch.mock.calls[index][1].method,
    body: global.fetch.mock.calls[index][1].body,
});

describe('balance checks', () => {
    beforeEach(() => {
        global.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => ({ account: { id: 3 } }) });
    });

    afterEach(() => {
        delete global.fetch;
        jest.restoreAllMocks();
    });

    it('adds a check’s difference by posting the amount the row showed, or says it’s right', async () => {
        expect(await addCheckDifference(12, -23.4)).toEqual({ account: { id: 3 } });
        expect(await acceptBalanceCheck(12)).toEqual({ account: { id: 3 } });

        expect(call(0)).toEqual({ url: '/api/v1/balance-checks/12/difference', method: 'POST', body: JSON.stringify({ difference: -23.4 }) });
        expect(call(1)).toEqual({ url: '/api/v1/balance-checks/12/accept', method: 'POST', body: undefined });
    });

    it('carries a refusal’s reasons, and tells the owner the first one', async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: false,
            status: 422,
            json: async () => ({ message: 'The given data was invalid.', errors: { difference: ['The balances changed since. Look again.'] } }),
        });

        const failure = await addCheckDifference(12, -23.4).catch((reason) => reason);

        expect(failure).toBeInstanceOf(AccountRequestError);
        expect(accountError(failure, 'Try again.')).toBe('The balances changed since. Look again.');
        expect(accountError(new AccountRequestError('Nothing to add.', 422), 'Try again.')).toBe('Nothing to add.');
        expect(accountError(new AccountRequestError('Server Error', 500), 'Try again.')).toBe('Try again.');
        expect(accountError(new Error('offline'), 'Try again.')).toBe('Try again.');
    });
});
