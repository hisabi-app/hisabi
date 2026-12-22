import { getCsrfToken } from './common.js';

// A failed request, with the server's message, its status and any field errors (a 422's errors.rate)
export class CurrencyRequestError extends Error {
    constructor(message, status, errors = {}) {
        super(message);
        this.status = status;
        this.errors = errors;
    }
}

const request = async (url, method = 'GET', body) => {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            ...(body ? { 'Content-Type': 'application/json' } : {}),
            ...(method === 'GET' ? {} : { 'X-CSRF-TOKEN': getCsrfToken() ?? '', 'X-Requested-With': 'XMLHttpRequest' }),
        },
        body: body ? JSON.stringify(body) : undefined,
    });
    const result = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new CurrencyRequestError(result.message || `HTTP error! status: ${response.status}`, response.status, result.errors ?? {});
    }

    return result;
};

// The app's own currency, the ones an account can be in, and the rates typed by hand:
// { main, options: ['AED', 'USD', …], typed: [{ currency, rate, day }] }
export const getCurrencies = () => request('/api/v1/currencies');

/**
 * A rate typed for today: what one unit of the currency is worth in the app's own
 * @param {string} currency
 * @param {number} rate
 */
export const saveExchangeRate = (currency, rate) => request(`/api/v1/exchange-rates/${encodeURIComponent(currency)}`, 'PUT', { rate });

// A failed request's words for the screen: a 422's first field error or message, else the fallback
export const currencyError = (reason, fallback) => {
    if (!(reason instanceof CurrencyRequestError) || reason.status !== 422) return fallback;

    const first = Object.values(reason.errors ?? {})[0];

    return (Array.isArray(first) ? first[0] : null) ?? reason.message ?? fallback;
};
