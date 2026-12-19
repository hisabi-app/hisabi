import { getTotalExpenses } from '../metrics';

describe('metric date ranges', () => {
    beforeEach(() => {
        global.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => ({ data: {} }) });
    });

    afterEach(() => {
        delete global.fetch;
        jest.restoreAllMocks();
    });

    // Same reasoning as dates.test.js: mock toISOString() rather than switch process.env.TZ, so this
    // fails on the old toISOString()-based formatDate() in any timezone, including CI's UTC, where
    // the real bug never actually shows up.
    it('sends the local calendar dates, not the UTC ones toISOString() would give', async () => {
        jest.spyOn(Date.prototype, 'toISOString').mockReturnValue('2026-10-31T20:00:00.000Z');

        await getTotalExpenses({ from: new Date(2026, 10, 1), to: new Date(2026, 10, 30) });

        expect(global.fetch.mock.calls[0][0]).toBe('/api/v1/metrics/total-expenses?from=2026-11-01&to=2026-11-30');
    });

    it('keeps a date that is already a calendar date', async () => {
        await getTotalExpenses({ from: '2026-11-01', to: '2026-11-30' });

        expect(global.fetch.mock.calls[0][0]).toBe('/api/v1/metrics/total-expenses?from=2026-11-01&to=2026-11-30');
    });
});
