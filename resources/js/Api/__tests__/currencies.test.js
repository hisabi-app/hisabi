import { currencyError, CurrencyRequestError, getCurrencies, saveExchangeRate } from '../currencies';

const call = (index = 0) => ({
    url: global.fetch.mock.calls[index][0],
    method: global.fetch.mock.calls[index][1].method,
    body: global.fetch.mock.calls[index][1].body ? JSON.parse(global.fetch.mock.calls[index][1].body) : undefined,
});

describe('currencies', () => {
    const list = { main: 'AED', options: ['AED', 'USD', 'KWD'], typed: [{ currency: 'KWD', rate: 11.95, day: '2026-12-20' }] };

    beforeEach(() => {
        global.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => list });
    });

    afterEach(() => {
        delete global.fetch;
        jest.restoreAllMocks();
    });

    it('reads the currencies an account can be in, with the rates typed by hand', async () => {
        expect(await getCurrencies()).toEqual(list);
        expect(call(0)).toEqual({ url: '/api/v1/currencies', method: 'GET', body: undefined });
    });

    it('saves a rate typed for today', async () => {
        await saveExchangeRate('KWD', 11.95);

        expect(call(0)).toEqual({ url: '/api/v1/exchange-rates/KWD', method: 'PUT', body: { rate: 11.95 } });
        expect(global.fetch.mock.calls[0][1].headers['Content-Type']).toBe('application/json');
    });

    it('carries a refusal’s reasons, and tells the owner the first one', async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: false,
            status: 422,
            json: async () => ({ message: 'Invalid', errors: { rate: ['The rate must be greater than 0.'] } }),
        });

        const reason = await saveExchangeRate('KWD', 0).catch((error) => error);

        expect(reason).toBeInstanceOf(CurrencyRequestError);
        expect(reason.status).toBe(422);
        expect(currencyError(reason, 'Try again.')).toBe('The rate must be greater than 0.');
        expect(currencyError(new Error('offline'), 'Try again.')).toBe('Try again.');
    });
});
