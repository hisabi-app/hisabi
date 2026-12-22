import { getCsrfToken } from './common.js';

// Only what was given: a missing key leaves the transaction's direction or account as it is
const accountFields = ({ direction, accountId }) => ({
    ...(direction !== undefined ? { direction } : {}),
    ...(accountId !== undefined ? { account_id: accountId } : {}),
});

export const getTransactions = async (page, searchQuery, filters = {}) => {
    const params = new URLSearchParams({
        page: page.toString(),
        perPage: '100',
        // Newest day first, so the page can group transactions by day
        sort: '-created_at,-id',
    });

    if (searchQuery) {
        params.append('filter[search]', searchQuery);
    }

    if (filters.brandId) {
        params.append('filter[brand_id]', filters.brandId);
    }
    if (filters.categoryId) {
        params.append('filter[category_id]', filters.categoryId);
    }
    if (filters.dateFrom) {
        params.append('filter[date_from]', filters.dateFrom);
    }
    if (filters.dateTo) {
        params.append('filter[date_to]', filters.dateTo);
    }
    // An account's id, or "none" for transactions without one
    if (filters.accountId) {
        params.append('filter[account_id]', filters.accountId);
    }

    const response = await fetch(`/api/v1/transactions?${params.toString()}`, {
        method: 'GET',
    });

    if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
    }

    const data = await response.json();

    return {
        data: {
            transactions: data,
        },
    };
};

/**
 * @param {{ amount: number | string, brandId: number, createdAt: string, note: string, direction?: 'out' | 'in', accountId?: number | null }} transaction
 * `direction` and `accountId` are sent only when given; `accountId: null` is "No account"
 */
export const createTransaction = async ({ amount, brandId, createdAt, note, direction, accountId }) => {
    const response = await fetch('/api/v1/transactions', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: JSON.stringify({
            amount,
            brand_id: brandId,
            created_at: createdAt,
            note,
            ...accountFields({ direction, accountId }),
        }),
    });

    if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
    }

    const data = await response.json();

    return {
        data: data,
    };
};

/**
 * @param {{ id: number, amount: number | string, brandId: number, createdAt: string, note: string, direction?: 'out' | 'in', accountId?: number | null }} transaction
 * A missing `direction` or `accountId` leaves it as it is; `accountId: null` takes the account off
 */
export const updateTransaction = async ({ id, amount, brandId, createdAt, note, direction, accountId }) => {
    const response = await fetch(`/api/v1/transactions/${id}`, {
        method: 'PUT',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: JSON.stringify({
            amount,
            brand_id: brandId,
            created_at: createdAt,
            note,
            ...accountFields({ direction, accountId }),
        }),
    });

    if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
    }

    const data = await response.json();

    return {
        data: data,
    };
};

/**
 * Moves every one of them to the brand, or none
 * @param {{ ids: number[], brandId: number }} change
 */
export const changeTransactionsBrand = async ({ ids, brandId }) => {
    const response = await fetch('/api/v1/transactions/brand', {
        method: 'PUT',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: JSON.stringify({
            ids,
            brand_id: brandId,
        }),
    });

    if (!response.ok) {
        const errorData = await response.json().catch(() => ({}));
        throw new Error(errorData.message || `HTTP error! status: ${response.status}`);
    }

    const data = await response.json();

    return {
        data: data,
    };
};

/**
 * Puts every one of them on the account (null: on no account), or none: the changed rows, as the list shows them
 * @param {number[]} ids
 * @param {number | null} accountId
 */
export const changeTransactionsAccount = async (ids, accountId) => {
    const response = await fetch('/api/v1/transactions/account', {
        method: 'PUT',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: JSON.stringify({
            ids,
            account_id: accountId,
        }),
    });

    if (!response.ok) {
        const errorData = await response.json().catch(() => ({}));
        throw new Error(errorData.message || `HTTP error! status: ${response.status}`);
    }

    const result = await response.json();

    // { data: [...] }; the brand change's own key, should the server answer the same way
    return result.data ?? result.transactions ?? [];
};

export const deleteTransaction = async (id) => {
    const response = await fetch(`/api/v1/transactions/${id}`, {
        method: 'DELETE',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
    });

    if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
    }

    const data = await response.json();

    return {
        data: data,
    };
};
