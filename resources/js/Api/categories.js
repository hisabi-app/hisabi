import { getCsrfToken } from './common.js';

// A refused save, in the server's words when it gave a reason (a 422's first error), e.g. a Savings category once accounts exist
const refusal = async (response) => {
    const result = await response.json().catch(() => ({}));
    const first = Object.values(result.errors ?? {})[0];
    const reason = response.status === 422 ? ((Array.isArray(first) ? first[0] : null) ?? result.message) : null;
    const error = new Error(reason || `HTTP error! status: ${response.status}`);
    error.reason = reason ?? null;

    return error;
};

export const getAllCategories = async () => {
    const response = await fetch('/api/v1/categories/all', {
        method: 'GET',
    });

    if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
    }

    const result = await response.json();

    return {
        data: {
            allCategories: result.data
        }
    };
}

export const createCategory = async ({name, type, color, icon}) => {
    const response = await fetch('/api/v1/categories', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: JSON.stringify({ name, type, color, icon })
    });

    if (!response.ok) {
        throw await refusal(response);
    }

    const result = await response.json();

    return {
        data: {
            createCategory: {
                ...result.category,
                transactionsCount: result.category.transactions_count
            }
        }
    };
}

export const updateCategory = async ({id, name, type, color, icon}) => {
    const response = await fetch(`/api/v1/categories/${id}`, {
        method: 'PUT',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: JSON.stringify({ name, type, color, icon })
    });

    if (!response.ok) {
        throw await refusal(response);
    }

    const result = await response.json();

    return {
        data: {
            updateCategory: {
                ...result.category,
                transactionsCount: result.category.transactions_count
            }
        }
    };
}

export const deleteCategory = async (id) => {
    const response = await fetch(`/api/v1/categories/${id}`, {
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

    const result = await response.json();

    return {
        data: {
            deleteCategory: result.category
        }
    };
}
