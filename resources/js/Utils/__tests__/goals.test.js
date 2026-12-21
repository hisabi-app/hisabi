import { dueLabel, goalPercentage, goalStatusText, pacePercentage } from '../goals';

describe('goal words and bars', () => {
    it('writes the status out', () => {
        expect(goalStatusText({ status: 'on_track', behind_by: 0, short_by: 0 })).toBe('On track');
        expect(goalStatusText({ status: 'behind', behind_by: 900.4, short_by: 0 })).toBe('Behind by 900');
        expect(goalStatusText({ status: 'ended', behind_by: 0, short_by: 1800 })).toBe('Ended 1,800 short');
        expect(goalStatusText({ status: 'reached', behind_by: 0, short_by: 0 })).toBe('Reached');
    });

    it('fills the bar with what is there, within 0 and 100', () => {
        expect(goalPercentage({ amount: 10000, progress: 6200 })).toBe(62);
        expect(goalPercentage({ amount: 10000, progress: 12000 })).toBe(100);
        expect(goalPercentage({ amount: 10000, progress: -500 })).toBe(0);
        expect(pacePercentage({ amount: 10000, expected: 5500 })).toBeCloseTo(55);
    });

    it('says the last day, with the year only when it is another one', () => {
        expect(dueLabel('2027-03-31', new Date(2027, 0, 10))).toBe('by 31 Mar');
        expect(dueLabel('2028-03-31', new Date(2027, 0, 10))).toBe('by 31 Mar 2028');
    });
});
