import { getCsrfToken } from './common.js';

// A failed request, with the server's message, its status and any field errors (a 422's errors)
export class TransferRequestError extends Error {
    constructor(message, status, errors = {}) {
        super(message);
        this.status = status;
        this.errors = errors;
    }
}

const request = async (url, method, body) => {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            ...(body ? { 'Content-Type': 'application/json' } : {}),
            'X-CSRF-TOKEN': getCsrfToken() ?? '',
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: body ? JSON.stringify(body) : undefined,
    });
    // A dismissal answers 204, with no body
    const result = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new TransferRequestError(result.message || `HTTP error! status: ${response.status}`, response.status, result.errors ?? {});
    }

    return result;
};

/**
 * What to tell the owner when a request failed: the server's first reason for a 422, else the fallback
 * @param {unknown} reason
 * @param {string} fallback
 */
export const transferError = (reason, fallback) => {
    if (!(reason instanceof TransferRequestError) || reason.status !== 422) return fallback;

    const first = Object.values(reason.errors ?? {})[0];

    return (Array.isArray(first) ? first[0] : null) ?? reason.message ?? fallback;
};

/**
 * Two legs, one on each account: { transactions: [out, in] }
 * @param {import('@/components/Transfers/types').TransferInput} input
 */
export const createTransfer = (input) => request('/api/v1/transfers', 'POST', input);

/**
 * The same fields: moves legs between accounts, changes amounts, day and note on both: { transactions }
 * @param {number} id
 * @param {import('@/components/Transfers/types').TransferInput} input
 */
export const updateTransfer = (id, input) => request(`/api/v1/transfers/${id}`, 'PUT', input);

// Removes both legs: { deleted: [ids] }
export const deleteTransfer = (id) => request(`/api/v1/transfers/${id}`, 'DELETE');

// Both legs become ordinary transactions again, with the brands they had: { transactions }
export const unlinkTransfer = (id) => request(`/api/v1/transfers/${id}/unlink`, 'POST');

// A money-out on one account and a money-in on another become one transfer: { transactions }
export const linkTransfer = (outTransactionId, inTransactionId) =>
    request('/api/v1/transfers/link', 'POST', { out_transaction_id: outTransactionId, in_transaction_id: inTransactionId });

// Not a transfer: the pair is never suggested again
export const dismissTransfer = (outTransactionId, inTransactionId) =>
    request('/api/v1/transfers/dismiss', 'POST', { out_transaction_id: outTransactionId, in_transaction_id: inTransactionId });

/**
 * A leg waiting for its other side: { account_id } links or makes it there, { untracked: true } closes it one-sided,
 * { brand_id } makes it an ordinary transaction of that brand. Answers { transactions }.
 * @param {number} transactionId
 * @param {import('@/components/Transfers/types').SettleChoice} choice
 */
export const settleLeg = (transactionId, choice) => request(`/api/v1/transactions/${transactionId}/settle`, 'POST', choice);
