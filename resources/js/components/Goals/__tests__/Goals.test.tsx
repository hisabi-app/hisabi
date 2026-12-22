import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { getGoalDetail } from '@/Api/goals';
import type { Goal } from '@/Utils/goals';
import Goals from '../Goals';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api/goals');
// TransactionRow imports Link; the real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }: { children?: React.ReactNode }) => <a {...props}>{children}</a>,
}));

const mockedGetGoalDetail = getGoalDetail as jest.Mock<typeof getGoalDetail>;

const goal = (overrides: Partial<Goal>): Goal => ({
    id: 1,
    name: 'Rainy day',
    amount: 10000,
    starts_on: '2027-01-01',
    due_on: '2027-03-31',
    progress: 6500,
    start_balance: 5000,
    expected: 5500,
    status: 'on_track',
    behind_by: 0,
    short_by: 0,
    color: 'green',
    icon: null,
    categories: [{ id: 3, name: 'Savings', type: 'SAVINGS', color: 'green', icon: null }],
    ...overrides,
});

afterEach(cleanup);

it('shows nothing without goals', () => {
    const { container } = render(<Goals goals={[]} onEdit={jest.fn()} onChange={jest.fn()} />);

    expect(container).toBeEmptyDOMElement();
});

it('lists each goal with what is there, its amount and its status in words', () => {
    render(
        <Goals
            goals={[goal({}), goal({ id: 2, name: 'New car', amount: 15000, progress: 4500, status: 'behind', behind_by: 900, due_on: '2027-06-30' })]}
            onEdit={jest.fn()}
            onChange={jest.fn()}
        />,
    );

    expect(screen.getByText('Rainy day')).toBeVisible();
    expect(screen.getByText('On track')).toBeVisible();
    expect(screen.getByText('6,500')).toBeVisible();
    expect(screen.getByText('of 10,000')).toBeVisible();
    expect(screen.getByText('Behind by 900')).toBeVisible();
    expect(screen.getByText('of 15,000')).toBeVisible();
});

it('opens a goal in a sheet with its line and what counted since it started', async () => {
    const onEdit = jest.fn();
    mockedGetGoalDetail.mockResolvedValue({
        goal: goal({}),
        running: { from: '2027-01-01', totals: [5000, 5000, 7000, 6500] },
        transactions: [],
    });

    render(<Goals goals={[goal({})]} onEdit={onEdit} onChange={jest.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Rainy day' }));

    await waitFor(() => expect(screen.getByRole('img', { name: /Progress toward/ })).toBeInTheDocument());
    expect(mockedGetGoalDetail).toHaveBeenCalledWith(1);
    expect(screen.getByText('Nothing in this category since the goal started.')).toBeVisible();

    fireEvent.click(screen.getByRole('button', { name: 'Edit goal' }));
    expect(onEdit).toHaveBeenCalledWith(expect.objectContaining({ id: 1 }));
});

it('names the accounts a goal adds up in its sheet', async () => {
    const overAccounts = goal({
        color: null,
        categories: [],
        accounts: [
            { id: 6, name: 'Rainy day', kind: 'savings' },
            { id: 8, name: 'Index fund', kind: 'investment' },
        ],
    });
    mockedGetGoalDetail.mockResolvedValue({ goal: overAccounts, running: { from: '2027-01-01', totals: [5000, 6500] }, transactions: [] });

    render(<Goals goals={[overAccounts]} onEdit={jest.fn()} onChange={jest.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Rainy day' }));

    await waitFor(() => expect(screen.getByText(/^Rainy day, Index fund · by/)).toBeVisible());
    expect(screen.getByText('Nothing on these accounts since the goal started.')).toBeVisible();
});
