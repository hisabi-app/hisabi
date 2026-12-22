import { getCsrfToken } from './common.js';

// A failed request, with the server's message, its status and any field errors (a 422's errors.numbers)
export class AccountRequestError extends Error {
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
        throw new AccountRequestError(result.message || `HTTP error! status: ${response.status}`, response.status, result.errors ?? {});
    }

    return result;
};

// { currency, net_worth, groups: [{ key, label, total, accounts }], closed }
export const getAccounts = () => request('/api/v1/accounts');

// Month ends in asset-style value, the last one today: [{ date, value }]
export const getNetWorthSeries = async (period = '1y') => (await request(`/api/v1/accounts/net-worth?period=${encodeURIComponent(period)}`)).points;

// { account, past: { count, elsewhere } }; a 422 carries errors.numbers when a number is another account's
export const createAccount = (input) => request('/api/v1/accounts', 'POST', input);

// { account, last_check }
export const getAccount = (id) => request(`/api/v1/accounts/${id}`);

export const updateAccount = (id, input) => request(`/api/v1/accounts/${id}`, 'PUT', input);

export const closeAccount = async (id, on) => (await request(`/api/v1/accounts/${id}/close`, 'POST', on ? { on } : {})).account;

export const reopenAccount = async (id) => (await request(`/api/v1/accounts/${id}/reopen`, 'POST')).account;

// What the delete changed: { transactions, checks }
export const deleteAccount = (id) => request(`/api/v1/accounts/${id}`, 'DELETE');

/**
 * Newest first, a page at a time: { items, next }
 * @param {number} id
 * @param {string | null} [before] the `next` cursor of the page before
 */
export const getAccountActivity = (id, before = null) =>
    request(`/api/v1/accounts/${id}/activity${before ? `?before=${encodeURIComponent(before)}` : ''}`);

// The balance over time in shown units: [{ date, value }]
export const getAccountSeries = async (id, period = '6m') =>
    (await request(`/api/v1/accounts/${id}/series?period=${encodeURIComponent(period)}`)).points;

// A typed balance (shown units) on a day: { check, account }. `time` (the browser's local HH:mm:ss) is sent only
// for the owner's own today, so the check sits at that moment instead of the day's end and later transactions still count.
export const addBalanceCheck = (id, { balance, on, time }) => request(`/api/v1/accounts/${id}/checks`, 'POST', { balance, on, time });

export const deleteBalanceCheck = async (id) => (await request(`/api/v1/balance-checks/${id}`, 'DELETE')).account;

// The gap before a check becomes a transaction on its day ("Unidentified Payment" or "Unidentified Income"): { transaction, account }.
// Sends the difference the row showed (bank − app), so the server can refuse with a 422 if its own figure has moved since.
export const addCheckDifference = (id, difference) => request(`/api/v1/balance-checks/${id}/difference`, 'POST', { difference });

// "It's right": the gap before a check stays, and the days after start from it: { account }
export const acceptBalanceCheck = (id) => request(`/api/v1/balance-checks/${id}/accept`, 'POST');

// A failed request's words for the screen: a 422's first field error or message, else the fallback
export const accountError = (reason, fallback) => {
    if (!(reason instanceof AccountRequestError) || reason.status !== 422) return fallback;

    const first = Object.values(reason.errors ?? {})[0];

    return (Array.isArray(first) ? first[0] : null) ?? reason.message ?? fallback;
};

/**
 * How many earlier transactions these numbers would bring: { count, elsewhere }
 * @param {string[]} numbers
 * @param {number | null} [accountId] the account they're for, when it exists already
 */
export const getPastTransactions = (numbers, accountId = null) => {
    const params = new URLSearchParams();
    numbers.forEach((number) => params.append('numbers[]', number));
    if (accountId) params.set('account', String(accountId));

    return request(`/api/v1/accounts/past?${params}`);
};

// Puts those transactions on the account: { moved, account }
export const assignPastTransactions = (id) => request(`/api/v1/accounts/${id}/past`, 'POST');

/**
 * A number SMS name (a new card) joins the account, and every transaction without an account from it moves there: { account, moved }.
 * A 422 carries errors.number when it isn't 3 to 6 digits or another account has it.
 * @param {number} id
 * @param {string} number
 */
export const addAccountNumber = (id, number) => request(`/api/v1/accounts/${id}/numbers`, 'POST', { number });
