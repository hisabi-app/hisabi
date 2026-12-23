import { afterEach, beforeAll, beforeEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import * as React from 'react';

import { getAccounts, getNetWorthSeries } from '@/Api/accounts';
import type { Account, AccountGroupKey, AccountsIndex } from '@/components/Accounts/types';
import Index from '../Index';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, ...props }: { children?: React.ReactNode }) => <a {...props}>{children}</a>,
}));
jest.mock('@/Layouts/Authenticated', () => ({ children }: { children?: React.ReactNode }) => <>{children}</>);
jest.mock('@/components/Accounts/AccountSheet', () => () => null);
jest.mock('@/Api/accounts', () => ({ getAccounts: jest.fn(), getNetWorthSeries: jest.fn() }));

const mockedAccounts = getAccounts as unknown as jest.Mock<() => Promise<AccountsIndex>>;
const mockedSeries = getNetWorthSeries as unknown as jest.Mock<() => Promise<unknown>>;
const scrollIntoView = jest.fn();

const LABELS: Record<AccountGroupKey, string> = {
    cash: 'Cash and bank',
    cards: 'Cards',
    investments: 'Investments',
    property: 'Property',
    other: 'Other assets',
    loans: 'Loans',
};

let nextId = 1;

const account = (name: string, group: AccountGroupKey, shown: number): Account => {
    const isDebt = group === 'cards' || group === 'loans';

    return {
        id: nextId++,
        name,
        kind: ({ cash: 'current', cards: 'credit_card', investments: 'investment', property: 'property', other: 'other', loans: 'loan' } as const)[
            group
        ],
        group,
        currency: 'AED',
        numbers: [],
        is_debt: isDebt,
        valued_by_hand: group !== 'cash' && group !== 'cards',
        balance: isDebt ? -shown : shown,
        shown,
        balance_main: shown,
        rate: 1,
        credit_limit: null,
        available: null,
        statement_day: null,
        due_day: null,
        exclude_from_totals: false,
        closed_on: null,
        position: 0,
        has_checks: true,
    };
};

const index = (netWorth: number, ...accounts: Account[]): AccountsIndex => ({
    currency: 'AED',
    net_worth: netWorth,
    groups: (Object.keys(LABELS) as AccountGroupKey[])
        .map((key) => {
            const members = accounts.filter((member) => member.group === key);

            return { key, label: LABELS[key], total: members.reduce((sum, member) => sum + member.shown, 0), accounts: members };
        })
        .filter((group) => group.accounts.length > 0),
    closed: [],
});

// 30,500 held in two groups, 10,200 owed in two: 20,300
const SPLIT = index(
    20300,
    account('Everyday', 'cash', 6500),
    account('Index fund', 'investments', 24000),
    account('Travel card', 'cards', 1200),
    account('Car loan', 'loans', 9000),
);

beforeAll(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    Element.prototype.scrollIntoView = scrollIntoView as unknown as typeof Element.prototype.scrollIntoView;
});

beforeEach(() => {
    mockedSeries.mockResolvedValue([]);
});

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
    jest.useRealTimers();
});

it('writes net worth out as what you have less what you owe, under the headline', async () => {
    mockedAccounts.mockResolvedValue(SPLIT);
    render(<Index auth={{}} />);

    const sum = await screen.findByRole('group', { name: 'How your net worth adds up' });

    expect(within(sum).getByText('You have').nextSibling).toHaveTextContent('30,500');
    expect(within(sum).getByText('You owe').nextSibling).toHaveTextContent('−10,200');
    expect(within(sum).getByText('Net worth').nextSibling).toHaveTextContent('20,300');
    expect(within(sum).getByRole('button', { name: 'Cash and bank 6,500' })).toBeVisible();
    expect(within(sum).getByRole('button', { name: 'Investments 24,000' })).toBeVisible();
    expect(within(sum).getByRole('button', { name: 'Cards 1,200' })).toBeVisible();
    expect(within(sum).getByRole('button', { name: 'Loans 9,000' })).toBeVisible();
});

it('draws both bars on one scale, the longer filling the width', async () => {
    mockedAccounts.mockResolvedValue(SPLIT);
    const { container } = render(<Index auth={{}} />);
    await screen.findByRole('group', { name: 'How your net worth adds up' });

    const bars = [...container.querySelectorAll<HTMLElement>('[data-group]')].map((segment) => segment.parentElement!);

    expect(bars[0].style.width).toBe('100%');
    expect(parseFloat(bars[bars.length - 1].style.width)).toBeCloseTo((10200 / 30500) * 100, 5);
    expect([...container.querySelectorAll('[data-group]')].map((segment) => segment.getAttribute('data-group'))).toEqual([
        'cash',
        'investments',
        'cards',
        'loans',
    ]);
});

it('scrolls to a group’s accounts and highlights them for a moment when its legend entry is tapped', async () => {
    mockedAccounts.mockResolvedValue(SPLIT);
    render(<Index auth={{}} />);
    const legend = await screen.findByRole('button', { name: 'Loans 9,000' });
    jest.useFakeTimers();

    fireEvent.click(legend);

    const panel = document.getElementById('accounts-loans')!;
    expect(scrollIntoView).toHaveBeenCalledTimes(1);
    expect(scrollIntoView.mock.contexts[0]).toBe(panel);
    expect(panel).toHaveClass('ring-2');
    expect(panel).toHaveFocus();
    expect(within(panel).getByText('Car loan')).toBeVisible();

    act(() => {
        jest.advanceTimersByTime(1600);
    });

    expect(panel).not.toHaveClass('ring-2');
});

it('scrolls to a group’s accounts when its part of a bar is tapped', async () => {
    mockedAccounts.mockResolvedValue(SPLIT);
    const { container } = render(<Index auth={{}} />);
    await screen.findByRole('group', { name: 'How your net worth adds up' });

    fireEvent.click(container.querySelector('[data-group="investments"]')!);

    expect(scrollIntoView.mock.contexts[0]).toBe(document.getElementById('accounts-investments'));
    expect(document.getElementById('accounts-investments')).toHaveClass('ring-2');
    expect(document.getElementById('accounts-cash')).not.toHaveClass('ring-2');
});

it('lists other assets in their own group after property and before loans, with their part of the bars', async () => {
    mockedAccounts.mockResolvedValue(
        index(
            321000,
            account('Everyday', 'cash', 4000),
            account('Home', 'property', 900000),
            account('School fees paid ahead', 'other', 12000),
            account('Rent deposit', 'other', 5000),
            account('Home loan', 'loans', 600000),
        ),
    );
    const { container } = render(<Index auth={{}} />);
    const sum = await screen.findByRole('group', { name: 'How your net worth adds up' });

    expect([...container.querySelectorAll('[data-group]')].map((segment) => segment.getAttribute('data-group'))).toEqual([
        'cash',
        'property',
        'other',
        'loans',
    ]);
    expect(container.querySelector('[data-group="other"]')).toHaveClass('bg-cat-teal');
    expect(within(sum).getByRole('button', { name: 'Other assets 17,000' })).toBeVisible();

    const panels = [...container.querySelectorAll<HTMLElement>('[id^="accounts-"]')].map((panel) => panel.id);
    expect(panels).toEqual(['accounts-cash', 'accounts-property', 'accounts-other', 'accounts-loans']);
    const other = document.getElementById('accounts-other')!;
    expect(within(other).getByText('Other assets')).toBeVisible();
    expect(within(other).getByText('School fees paid ahead')).toBeVisible();
    expect(within(other).getByText('Rent deposit')).toBeVisible();
});

it('shows only the headline when there’s one part to split', async () => {
    mockedAccounts.mockResolvedValue(index(9500, account('Everyday', 'cash', 6500), account('Rainy day', 'cash', 3000)));
    render(<Index auth={{}} />);

    expect(await screen.findByText('9,500')).toBeVisible();
    expect(screen.queryByRole('group', { name: 'How your net worth adds up' })).not.toBeInTheDocument();
    expect(screen.queryByText('You have')).not.toBeInTheDocument();
});
