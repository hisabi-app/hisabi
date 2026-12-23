import { mainCurrency } from '@/components/Wallet/format';
import { shownInMain } from './format';
import type { AccountGroupKey, AccountsIndex } from './types';

// One group's part of a side: what its accounts on that side come to in the app's currency, and that in whole units
// as the page writes it (positive on both sides)
export interface SplitSegment {
    group: AccountGroupKey;
    label: string;
    value: number;
    shown: number;
}

// "You have" or "You owe": its segments in the Accounts page's group order, and their whole-unit total
export interface SplitSide {
    total: number;
    segments: SplitSegment[];
}

export interface NetWorthSplit {
    have: SplitSide | null;
    owe: SplitSide | null;
    // The headline's net worth in whole units, which have − owe always comes to
    net: number;
    // The longer side, which fills the width
    scale: number;
}

// Each group's color in the bars, from the category palette: the same group, the same color, on either side
export const GROUP_COLORS: Record<AccountGroupKey, string> = {
    cash: 'bg-cat-blue',
    cards: 'bg-cat-purple',
    investments: 'bg-cat-green',
    property: 'bg-cat-indigo',
    // The palette's quiet teal, which no category takes
    other: 'bg-cat-teal',
    loans: 'bg-cat-gray',
};

// A whole number as the headline writes it: half away from zero, and never −0
export const wholeUnits = (value: number): number => {
    const whole = Math.round(Math.abs(value));

    return value < 0 && whole !== 0 ? -whole : whole;
};

// Whole units for signed parts that add up to exactly the target: each part rounded down, then the units left over
// go one each to the parts with the largest remainders. So no part is off by a unit or more, and none changes sign.
export const apportion = (values: number[], target: number): number[] => {
    const floors = values.map((value) => Math.floor(value));
    const left = Math.max(0, Math.min(values.length, target - floors.reduce((sum, floor) => sum + floor, 0)));
    const byRemainder = values.map((value, i) => ({ i, remainder: value - floors[i] })).sort((a, b) => b.remainder - a.remainder || a.i - b.i);

    byRemainder.slice(0, left).forEach(({ i }) => (floors[i] += 1));

    return floors;
};

const sumOf = (values: number[]): number => values.reduce((total, value) => total + value, 0);

// How the Accounts page's net worth adds up: what the counted accounts hold ("You have") and what's owed on them
// ("You owe"), each by group. An account goes by the sign of its balance in the app's currency (an overdrawn current
// account is owed; a card in credit is held), and is left out where net worth leaves it out: excluded from totals,
// closed, or in a currency with no rate. In whole units that add up exactly: have − owe is the headline, and each
// side's parts are its total. Null when there's nothing to split (one part, or none), or when the accounts don't come
// to the headline's figure.
export const netWorthSplit = (data: AccountsIndex, main = mainCurrency()): NetWorthSplit | null => {
    // Each side's parts, positive, in the page's group order
    const sides = [1, -1].map((sign) =>
        data.groups
            .map((group) => {
                let value = 0;

                for (const account of group.accounts) {
                    if (account.exclude_from_totals || account.closed_on) continue;

                    const shown = shownInMain(account, main);
                    if (shown === null) continue;

                    // Asset-style, as net worth adds it up: a debt's shown amount is what's owed
                    const balance = account.is_debt ? -shown : shown;
                    if (balance * sign > 0) value += balance * sign;
                }

                return { group: group.key, label: group.label, value };
            })
            .filter((part) => part.value > 0),
    );
    const [haveParts, oweParts] = sides;
    const haveValue = sumOf(haveParts.map((part) => part.value));
    const oweValue = sumOf(oweParts.map((part) => part.value));

    if (Math.abs(haveValue - oweValue - data.net_worth) >= 0.005) return null;

    // The headline's figure, split between the two sides, then each side's total between its parts
    const net = wholeUnits(data.net_worth);
    const [haveTotal, owedTotal] = apportion([haveValue, -oweValue], net);
    // What's owed, as a positive amount (apportion gives it signed, as net worth adds it)
    const oweTotal = -owedTotal;

    const sideOf = (parts: typeof haveParts, total: number): SplitSide | null => {
        const whole = apportion(
            parts.map((part) => part.value),
            total,
        );
        const segments = parts.map((part, i) => ({ ...part, shown: whole[i] })).filter((segment) => segment.shown > 0);

        return segments.length > 0 && sumOf(whole) === total ? { total, segments } : null;
    };

    const have = sideOf(haveParts, haveTotal);
    const owe = sideOf(oweParts, oweTotal);

    if ((have?.segments.length ?? 0) + (owe?.segments.length ?? 0) < 2) return null;
    if ((have?.total ?? 0) - (owe?.total ?? 0) !== net) return null;

    return { have, owe, net, scale: Math.max(have?.total ?? 0, owe?.total ?? 0) };
};
