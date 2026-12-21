import { getCsrfToken } from './common.js';

export const getTransactions = async (page, searchQuery, filters = {}) => {
    const params = new URLSearchParams({
        page: page.toString(),
        perPage: '100',
        // Newest day first, so the page can group transactions by day
        sort: '-created_at,-id'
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

    const response = await fetch(`/api/v1/transactions?${params.toString()}`, {
        method: 'GET',
    });

    if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
    }

    const data = await response.json();
    
    return {
        data: {
            transactions: data
        }
    };
}

export const createTransaction = async ({amount, brandId, createdAt, note}) => {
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
            note
        })
    });

    if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
    }

    const data = await response.json();

    return {
        data: data
    };
}

export const updateTransaction = async ({id, amount, brandId, createdAt, note}) => {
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
            note
        })
    });

    if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
    }

    const data = await response.json();

    return {
        data: data
    };
}

/**
 * Moves every one of them to the brand, or none
 * @param {{ ids: number[], brandId: number }} change
 */
export const changeTransactionsBrand = async ({ids, brandId}) => {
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
            brand_id: brandId
        })
    });

    if (!response.ok) {
        const errorData = await response.json().catch(() => ({}));
        throw new Error(errorData.message || `HTTP error! status: ${response.status}`);
    }

    const data = await response.json();

    return {
        data: data
    };
}

export const deleteTransaction = async (id) => {
    const response = await fetch(`/api/v1/transactions/${id}`, {
        method: 'DELETE',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin'
    });

    if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
    }

    const data = await response.json();

    return {
        data: data
    };
}
