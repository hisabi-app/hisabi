import { describe, it, expect, afterEach } from '@jest/globals';
import { accountFilterChoice, accountFilterValue, getInitialDateRange } from '../Filters';
import { toLocalDate } from '@/Utils/dates';

describe('getInitialDateRange', () => {
    const RealDate = global.Date;

    afterEach(() => {
        global.Date = RealDate;
    });

    // `new Date('yyyy-mm-dd')` always parses the string as UTC midnight - that part doesn't depend on
    // the host - but reading it back in local time only misses the day west of UTC, and neither this
    // machine nor CI is west of UTC. So the only way to prove the fix doesn't go through that call is
    // to make it return an instant that already reads back a day early, the way a UTC-5 host's
    // `new Date('2026-11-01')` would. parseISO never builds a Date from a bare string (it parses the
    // digits itself and applies them as local fields), so it is untouched by this and stays correct.
    it("reads saved yyyy-mm-dd strings as local calendar days, not new Date()'s UTC midnight", () => {
        global.Date = class extends RealDate {
            constructor(...args: any[]) {
                if (args.length === 1 && typeof args[0] === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(args[0])) {
                    super(new RealDate(args[0]).getTime() - 20 * 60 * 60 * 1000);
                } else {
                    // @ts-ignore - forwarding whatever arguments this Date overload was called with
                    super(...args);
                }
            }
        } as DateConstructor;

        const range = getInitialDateRange('2026-11-01', '2026-11-30');

        expect(toLocalDate(range?.from)).toBe('2026-11-01');
        expect(toLocalDate(range?.to)).toBe('2026-11-30');
    });

    it('returns undefined without both dates', () => {
        expect(getInitialDateRange(undefined, undefined)).toBeUndefined();
        expect(getInitialDateRange('2026-11-01', undefined)).toBeUndefined();
    });
});

describe('the account filter', () => {
    it('writes all, none and an account the way the URL and the API take them', () => {
        expect(accountFilterValue(undefined)).toBe('');
        expect(accountFilterValue(null)).toBe('none');
        expect(accountFilterValue(7)).toBe('7');
    });

    it('reads them back', () => {
        expect(accountFilterChoice('')).toBeUndefined();
        expect(accountFilterChoice(null)).toBeUndefined();
        expect(accountFilterChoice('none')).toBeNull();
        expect(accountFilterChoice('7')).toBe(7);
    });
});
