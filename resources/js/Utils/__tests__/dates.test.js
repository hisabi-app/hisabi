import { toLocalDate } from '../dates';

describe('toLocalDate', () => {
    const originalTz = process.env.TZ;

    afterEach(() => {
        process.env.TZ = originalTz;
    });

    it('gives the local calendar date east of UTC', () => {
        process.env.TZ = 'Asia/Dubai';

        expect(toLocalDate(new Date(2026, 10, 1))).toBe('2026-11-01');
        expect(toLocalDate(new Date(2026, 10, 30, 23, 59))).toBe('2026-11-30');
    });

    it('gives the local calendar date west of UTC', () => {
        process.env.TZ = 'America/New_York';

        expect(toLocalDate(new Date(2026, 10, 30, 22, 0))).toBe('2026-11-30');
    });

    it('keeps a calendar date and passes empty values through', () => {
        expect(toLocalDate('2026-11-01')).toBe('2026-11-01');
        expect(toLocalDate(null)).toBeNull();
        expect(toLocalDate(undefined)).toBeNull();
    });
});
