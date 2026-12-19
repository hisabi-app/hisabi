import { expect, it } from '@jest/globals';
import { accessLabel, appDetail, changeDetail, timeAgo, withChange, type AiApp, type AiChange } from '../aiApps';

const now = new Date('2026-12-20T10:00:00Z');
const ago = (seconds: number) => new Date(now.getTime() - seconds * 1000).toISOString();

const app = (overrides: Partial<AiApp> = {}): AiApp => ({
    id: 'client-1',
    name: 'Claude',
    access: 'write',
    connected_at: ago(86400),
    last_used_at: null,
    ...overrides,
});

const change = (overrides: Partial<AiChange> = {}): AiChange => ({
    group: 'group-1',
    summary: 'Added 40.00 at Corner Shop',
    app: 'ChatGPT',
    created_at: ago(7200),
    undone_at: null,
    ...overrides,
});

it('names access the way the approval screen offered it', () => {
    expect(accessLabel('write')).toBe('See and change');
    expect(accessLabel('read')).toBe('See only');
});

it('says how long ago, rounding down', () => {
    expect(timeAgo(ago(5), now)).toBe('just now');
    expect(timeAgo(ago(90), now)).toBe('1 minute ago');
    expect(timeAgo(ago(3599), now)).toBe('59 minutes ago');
    expect(timeAgo(ago(7200), now)).toBe('2 hours ago');
    expect(timeAgo(ago(3 * 86400), now)).toBe('3 days ago');
});

it('reads a server clock a little ahead as just now', () => {
    expect(timeAgo(ago(-20), now)).toBe('just now');
});

it('describes an app by its access and last use', () => {
    expect(appDetail(app({ last_used_at: ago(300) }), now)).toBe('See and change · used 5 minutes ago');
    expect(appDetail(app({ access: 'read' }), now)).toBe('See only · not used yet');
});

it('says which app made a change, and when', () => {
    expect(changeDetail(change(), now)).toBe('From ChatGPT · 2 hours ago');
});

it('swaps in a change just undone, leaving the rest', () => {
    const other = change({ group: 'group-2', summary: 'Renamed a brand' });
    const undone = change({ undone_at: now.toISOString() });

    expect(withChange([change(), other], undone)).toEqual([undone, other]);
    expect(withChange(null, undone)).toBeNull();
});
