import { formatDistanceStrict } from 'date-fns';

// Settings → AI apps and Changes made by AI apps, as the API sends them

export interface AiApp {
    id: string;
    name: string;
    // From the scopes of its live tokens: mcp:write is "write"
    access: 'write' | 'read';
    connected_at: string;
    last_used_at: string | null;
}

export interface AiChange {
    group: string;
    summary: string;
    app: string;
    created_at: string;
    undone_at: string | null;
}

// The words the approval screen used for the same choice
export const accessLabel = (access: AiApp['access']): string => (access === 'write' ? 'See and change' : 'See only');

// "just now", "5 minutes ago", "2 hours ago", "3 days ago"
export const timeAgo = (iso: string, now: Date = new Date()): string => {
    const date = new Date(iso);

    // A clock a little ahead of the server's reads as now, not "in 1 minute"
    if (now.getTime() - date.getTime() < 60_000) return 'just now';

    return formatDistanceStrict(date, now, { addSuffix: true, roundingMethod: 'floor' });
};

// "See and change · used 5 minutes ago"
export const appDetail = (app: AiApp, now?: Date): string =>
    `${accessLabel(app.access)} · ${app.last_used_at ? `used ${timeAgo(app.last_used_at, now)}` : 'not used yet'}`;

// "From Claude · 2 hours ago"
export const changeDetail = (change: AiChange, now?: Date): string => `From ${change.app} · ${timeAgo(change.created_at, now)}`;

// The list with one change swapped for its newer copy (just undone), found by its group
export const withChange = (changes: AiChange[] | null, change: AiChange): AiChange[] | null =>
    changes && changes.map((candidate) => (candidate.group === change.group ? change : candidate));
