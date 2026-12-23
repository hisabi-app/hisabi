import { afterEach, beforeAll, beforeEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import * as React from 'react';

import { getBudgets } from '@/Api/budgets';
import { getGoals } from '@/Api/goals';
import { getBudgetDetail } from '@/Api/home';
import { notifyDataChanged } from '@/hooks/useDataChanged';
import Index from '../Index';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, ...props }: { children?: React.ReactNode }) => <a {...props}>{children}</a>,
    usePage: () => ({ props: { nav: null } }),
    router: { visit: jest.fn(), reload: jest.fn() },
}));
// The page on its own, without the sidebar and the Add dialogs
jest.mock('@/Layouts/Authenticated', () => ({ children }: { children?: React.ReactNode }) => <>{children}</>);
jest.mock('../Create', () => () => null);
jest.mock('@/components/Goals/GoalForm', () => () => null);
// jsdom has no IntersectionObserver: the list is always in view
jest.mock('@/hooks/useInView', () => ({ useInView: () => [() => {}, true] }));
jest.mock('@/Api/budgets');
jest.mock('@/Api/goals');
jest.mock('@/Api/home');

const mockedGetBudgets = getBudgets as unknown as jest.Mock<() => Promise<unknown>>;
const mockedGetGoals = getGoals as unknown as jest.Mock<() => Promise<unknown>>;
const mockedGetBudgetDetail = getBudgetDetail as unknown as jest.Mock<(id: number) => Promise<unknown>>;

const groceries = { id: 4, name: 'Groceries', color: 'green', icon: 'ShoppingCart' };

const budget = {
    id: 7,
    name: 'Food',
    amount: 2000,
    reoccurrence: 'MONTHLY',
    total_spent_percentage: 30,
    start_at_date: '2027-03-01',
    end_at_date: '2027-04-01',
    remaining_to_spend: 1400,
    total_margin_per_day: 50,
    remaining_days: 20,
    elapsed_days_percentage: 35,
    is_saving: false,
    total_transactions_amount: 600,
    color: 'green',
    icon: 'ShoppingCart',
};

beforeAll(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
});

beforeEach(() => {
    mockedGetBudgets.mockResolvedValue({ data: { budgets: [budget, { ...budget, id: 9, name: 'Fun', total_transactions_amount: 100 }] } });
    mockedGetGoals.mockResolvedValue([]);
    mockedGetBudgetDetail.mockResolvedValue({
        budget: { ...budget, status: 'on_track' },
        category: groceries,
        brands: [{ id: 21, name: 'Corner Market', total: 600, count: 3 }],
        transactions: [
            {
                id: 31,
                amount: 250,
                note: null,
                created_at: '2027-03-04',
                brand: { id: 21, name: 'Corner Market', category: { ...groceries, type: 'EXPENSES' } },
                direction: 'out',
            },
        ],
    });
});

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
});

it("opens a budget's transactions in the same sheet the home uses", async () => {
    render(<Index auth={{}} hasHistory={false} />);

    fireEvent.click(await screen.findByRole('button', { name: 'Food' }));

    const sheet = await screen.findByRole('dialog');
    expect(mockedGetBudgetDetail).toHaveBeenCalledWith(7);
    expect(await within(sheet).findByRole('heading', { name: 'Food' })).toBeVisible();
    expect(within(sheet).getByText('Groceries · 4 Mar')).toBeVisible();
    expect(within(sheet).getByText('250.00')).toBeVisible();
});

it("leaves the sheet shut when the budget's menu is used", async () => {
    render(<Index auth={{}} hasHistory={false} />);

    const menu = await screen.findByRole('button', { name: 'More actions for Food' });
    fireEvent.click(menu);
    // jsdom has no PointerEvent, so the menu opens from the keyboard here
    fireEvent.keyDown(menu, { key: 'Enter' });

    expect(await screen.findByRole('menuitem', { name: 'Delete' })).toBeVisible();
    expect(screen.queryByRole('heading', { name: 'Food' })).not.toBeInTheDocument();
    expect(mockedGetBudgetDetail).not.toHaveBeenCalled();
});

it('reloads the budgets when the sheet closes and when transactions change', async () => {
    render(<Index auth={{}} hasHistory={false} />);

    fireEvent.click(await screen.findByRole('button', { name: 'Food' }));
    await screen.findByRole('dialog');
    expect(mockedGetBudgets).toHaveBeenCalledTimes(1);

    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
    await waitFor(() => expect(mockedGetBudgets).toHaveBeenCalledTimes(2));

    act(() => notifyDataChanged());
    await waitFor(() => expect(mockedGetBudgets).toHaveBeenCalledTimes(3));
    expect(mockedGetGoals).toHaveBeenCalledTimes(2);
});
