import { format } from 'date-fns';

// A calendar date as the API reads it (YYYY-MM-DD), from local time: toISOString() is UTC, so east of UTC it gives the day before
export const toLocalDate = (date: Date | string | null | undefined): string | null => {
    if (!date) return null;
    if (typeof date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(date)) return date;

    return format(new Date(date), 'yyyy-MM-dd');
};
