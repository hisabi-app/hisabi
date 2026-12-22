import { accountError, AccountRequestError } from '../accounts';
import { moveBrandToAccount, previewMoveBrandToAccount } from '../brands';

const call = (index = 0) => ({
    url: global.fetch.mock.calls[index][0],
    method: global.fetch.mock.calls[index][1].method,
    body: global.fetch.mock.calls[index][1].body,
});

describe('moving a brand onto an account', () => {
    beforeEach(() => {
        global.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => ({ count: 3 }) });
    });

    afterEach(() => {
        delete global.fetch;
        jest.restoreAllMocks();
    });

    it('previews with the other side as the server reads it', async () => {
        expect(await previewMoveBrandToAccount(5, 6, 'untracked')).toEqual({ count: 3 });
        await previewMoveBrandToAccount(5, 6, 'waiting');
        await previewMoveBrandToAccount(5, 6, 3);

        expect(call(0)).toEqual({ url: '/api/v1/brands/5/move-to-account/preview?account_id=6&other=untracked', method: 'GET', body: undefined });
        expect(call(1).url).toBe('/api/v1/brands/5/move-to-account/preview?account_id=6&other=waiting');
        expect(call(2).url).toBe('/api/v1/brands/5/move-to-account/preview?account_id=6&other=account%3A3');
    });

    it('moves them with the other side, an account by its id', async () => {
        await moveBrandToAccount(5, 6, 'untracked');
        await moveBrandToAccount(5, 6, 3);

        expect(call(0)).toEqual({
            url: '/api/v1/brands/5/move-to-account',
            method: 'POST',
            body: JSON.stringify({ account_id: 6, other: 'untracked' }),
        });
        expect(JSON.parse(call(1).body)).toEqual({ account_id: 6, other: 3 });
    });

    it('carries a refusal’s reason', async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: false,
            status: 422,
            json: async () => ({ message: 'The given data was invalid.', errors: { brand: ['Only a Savings or Investment brand can move.'] } }),
        });

        const failure = await moveBrandToAccount(5, 6, 'untracked').catch((reason) => reason);

        expect(failure).toBeInstanceOf(AccountRequestError);
        expect(accountError(failure, 'Try again.')).toBe('Only a Savings or Investment brand can move.');
    });
});
