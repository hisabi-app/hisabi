import { toLocalDate as formatDate } from '../Utils/dates';

const getMetric = async (endpoint, params = {}) => {
    const filteredParams = Object.fromEntries(
        Object.entries(params).filter(([_, v]) => v != null)
    );
    const searchParams = new URLSearchParams(filteredParams);
    const url = searchParams.toString()
        ? `/api/v1/metrics/${endpoint}?${searchParams}`
        : `/api/v1/metrics/${endpoint}`;

    const response = await fetch(url, {
        method: 'GET',
        credentials: 'same-origin',
    });

    if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
    }

    return await response.json();
};

export const getCirclePack = (dateRange) => getMetric('circle-pack', { from: formatDate(dateRange?.from), to: formatDate(dateRange?.to) });
