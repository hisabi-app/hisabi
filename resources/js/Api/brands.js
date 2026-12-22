import { AccountRequestError } from './accounts.js';
import { getCsrfToken } from './common.js';

export const getAllBrands = async () => {
    const response = await fetch('/api/v1/brands/all', {
        method: 'GET',
    });

    if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
    }

    const result = await response.json();

    return {
        data: {
            allBrands: result.data
        }
    };
}

export const getBrands = async (page, searchQuery) => {
    const params = new URLSearchParams({
        page: page.toString(),
        perPage: '50'
    });

    if (searchQuery) {
        params.append('filter[search]', searchQuery);
    }

    const response = await fetch(`/api/v1/brands?${params.toString()}`, {
        method: 'GET',
    });

    if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
    }

    const data = await response.json();

    return {
        data: {
            brands: data
        }
    };
}

export const createBrand = async ({name, categoryId}) => {
    const response = await fetch('/api/v1/brands', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: JSON.stringify({
            name: name,
            category_id: categoryId
        })
    });

    if (!response.ok) {
        const errorData = await response.json();
        throw new Error(errorData.message || `HTTP error! status: ${response.status}`);
    }

    const result = await response.json();

    return {
        data: {
            createBrand: result.brand
        }
    };
}

/**
 * @param {{ id: number, name: string, categoryId: number, aliases?: string[] }} brand
 */
export const updateBrand = async ({id, name, categoryId, aliases}) => {
    const response = await fetch(`/api/v1/brands/${id}`, {
        method: 'PUT',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: JSON.stringify({
            name: name,
            category_id: categoryId,
            ...(aliases !== undefined && { aliases }),
        })
    });

    if (!response.ok) {
        const errorData = await response.json();
        throw new Error(errorData.message || `HTTP error! status: ${response.status}`);
    }

    const result = await response.json();

    return {
        data: {
            updateBrand: result.brand
        }
    };
}

export const deleteBrand = async (id) => {
    const response = await fetch(`/api/v1/brands/${id}`, {
        method: 'DELETE',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
    });

    if (!response.ok) {
        const errorData = await response.json();
        throw new Error(errorData.message || `HTTP error! status: ${response.status}`);
    }

    const result = await response.json();

    return {
        data: {
            deleteBrand: result.brand
        }
    };
}

// JSON in and out; a refusal carries the server's reasons (AccountRequestError), so accountError() can say the first
const send = async (url, method = 'GET', body) => {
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

/**
 * What moving a Savings or Investment brand's transactions onto an account would do, in the app's currency:
 * { count, into: { count, total }, out_of: { count, total }, earliest, latest, already_on_accounts }
 * @param {number} id the brand
 * @param {number} accountId
 * @param {import('@/components/Accounts/types').MoveOther} other their other side: "waiting", "untracked" or an account's id
 */
export const previewMoveBrandToAccount = (id, accountId, other) => {
    const params = new URLSearchParams({ account_id: String(accountId), other: typeof other === 'number' ? `account:${other}` : other });

    return send(`/api/v1/brands/${id}/move-to-account/preview?${params}`);
};

/**
 * Each of the brand's transactions becomes a transfer leg on the account (in for money put in, out for money taken out),
 * its other side as chosen: { moved, account }
 * @param {number} id the brand
 * @param {number} accountId
 * @param {import('@/components/Accounts/types').MoveOther} other
 */
export const moveBrandToAccount = (id, accountId, other) => send(`/api/v1/brands/${id}/move-to-account`, 'POST', { account_id: accountId, other });
