import { getTotalExpenses } from '../metrics';

describe('metric date ranges', () => {
    const originalTz = process.env.TZ;

    beforeEach(() => {
        // East of UTC, local midnight is still the day before in UTC
        process.env.TZ = 'Asia/Dubai';
        global.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => ({ data: {} }) });
    });

    afterEach(() => {
        process.env.TZ = originalTz;
        delete global.fetch;
    });

    it('sends the local calendar dates that were picked', async () => {
        await getTotalExpenses({ from: new Date(2026, 10, 1), to: new Date(2026, 10, 30) });

        expect(global.fetch.mock.calls[0][0]).toBe('/api/v1/metrics/total-expenses?from=2026-11-01&to=2026-11-30');
    });

    it('keeps a date that is already a calendar date', async () => {
        await getTotalExpenses({ from: '2026-11-01', to: '2026-11-30' });

        expect(global.fetch.mock.calls[0][0]).toBe('/api/v1/metrics/total-expenses?from=2026-11-01&to=2026-11-30');
    });
});
