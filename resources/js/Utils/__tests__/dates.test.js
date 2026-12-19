import { toLocalDate } from '../dates';

describe('toLocalDate', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    // toISOString() is UTC, so a timezone bug only shows up away from UTC - switching
    // process.env.TZ mid-test doesn't reliably change Date's behaviour in Jest, and even
    // when it does, CI runs UTC where the bug wouldn't show up anyway. Mocking toISOString()
    // directly simulates the UTC reading a non-UTC host would produce, regardless of the
    // timezone this test actually runs under.
    it('gives the local calendar date even when toISOString() would roll it back a day (east of UTC)', () => {
        jest.spyOn(Date.prototype, 'toISOString').mockReturnValue('2026-10-31T20:00:00.000Z');

        expect(toLocalDate(new Date(2026, 10, 1))).toBe('2026-11-01');
    });

    it('gives the local calendar date even when toISOString() would roll it forward a day (west of UTC)', () => {
        jest.spyOn(Date.prototype, 'toISOString').mockReturnValue('2026-12-01T03:00:00.000Z');

        expect(toLocalDate(new Date(2026, 10, 30, 22, 0))).toBe('2026-11-30');
    });

    it('keeps a calendar date string and passes empty values through', () => {
        expect(toLocalDate('2026-11-01')).toBe('2026-11-01');
        expect(toLocalDate(null)).toBeNull();
        expect(toLocalDate(undefined)).toBeNull();
    });
});
