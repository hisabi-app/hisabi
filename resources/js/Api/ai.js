import { getCsrfToken } from './common.js';

// Settings → AI apps and Changes made by AI apps
const request = async (url, method = 'GET') => {
    const response = await fetch(url, {
        method,
        headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
    });

    const result = await response.json().catch(() => ({}));

    if (!response.ok) {
        // The server's own words, such as why a change can't be undone, with the status to tell them apart
        const error = new Error(result.message || `HTTP error! status: ${response.status}`);
        error.status = response.status;
        throw error;
    }

    return result;
};

// The apps connected over MCP: [{ id, name, access: 'write' | 'read', connected_at, last_used_at }]
export const getAiApps = async () => (await request('/api/v1/ai/apps')).data;

export const revokeAiApp = async (id) => (await request(`/api/v1/ai/apps/${encodeURIComponent(id)}`, 'DELETE')).app;

// The latest changes, newest first: [{ group, summary, app, created_at, undone_at }]
export const getAiChanges = async ({ limit = 5 } = {}) => (await request(`/api/v1/ai/changes?limit=${limit}`)).data;

// The change, now undone; throws with status 422 and the reason when it can't be
export const undoAiChange = async (group) => (await request(`/api/v1/ai/changes/${encodeURIComponent(group)}/undo`, 'POST')).change;
