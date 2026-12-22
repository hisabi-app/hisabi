import { afterEach, beforeAll, beforeEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { getAllCategories } from '@/Api';
import { createGoal, getGoalBalance, updateGoal } from '@/Api/goals';
import type { NavAccount } from '@/components/Shell/navigation';
import type { Goal } from '@/Utils/goals';
import GoalForm from '../GoalForm';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api');
jest.mock('@/Api/goals');

const mockedGetAllCategories = getAllCategories as jest.Mock<typeof getAllCategories>;
const mockedCreateGoal = createGoal as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedUpdateGoal = updateGoal as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedGetGoalBalance = getGoalBalance as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

beforeAll(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
});

beforeEach(() => {
    mockedGetGoalBalance.mockResolvedValue(0);
});

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
});

const accounts: NavAccount[] = [
    { id: 3, name: 'Everyday', kind: 'current', group: 'cash', shown: 12000, is_debt: false, attention: false },
    { id: 6, name: 'Rainy day', kind: 'savings', group: 'cash', shown: 30000, is_debt: false, attention: false },
    { id: 8, name: 'Index fund', kind: 'investment', group: 'investments', shown: 18000, is_debt: false, attention: false },
    { id: 9, name: 'Car loan', kind: 'loan', group: 'loans', shown: 40000, is_debt: true, attention: false },
];

const goal = (overrides: Partial<Goal>): Goal => ({
    id: 1,
    name: 'Rainy day fund',
    amount: 50000,
    starts_on: '2026-01-01',
    due_on: '2099-12-31',
    progress: 30000,
    start_balance: 20000,
    expected: 25000,
    status: 'on_track',
    behind_by: 0,
    short_by: 0,
    color: null,
    icon: null,
    categories: [],
    accounts: [{ id: 6, name: 'Rainy day', kind: 'savings' }],
    ...overrides,
});

const fill = () => {
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Rainy day fund' } });
    fireEvent.change(screen.getByLabelText('Reach (AED)'), { target: { value: '50000' } });
    fireEvent.change(screen.getByLabelText('By'), { target: { value: '2099-12-31' } });
};

it('says the categories failed to load, not that there are none', async () => {
    mockedGetAllCategories.mockRejectedValue(new Error('network blip'));

    render(<GoalForm open goal={null} onClose={jest.fn()} onSaved={jest.fn()} />);

    await waitFor(() => expect(screen.getByText("Couldn't load your categories.")).toBeVisible());
    expect(screen.queryByText('Add a category first.')).not.toBeInTheDocument();
});

it('retries the load instead of staying stuck on the error', async () => {
    mockedGetAllCategories
        .mockRejectedValueOnce(new Error('network blip'))
        .mockResolvedValueOnce({ data: { allCategories: [{ id: 1, name: 'Groceries', type: 'EXPENSES', color: 'blue', icon: null }] } });

    render(<GoalForm open goal={null} onClose={jest.fn()} onSaved={jest.fn()} />);

    await waitFor(() => expect(screen.getByText("Couldn't load your categories.")).toBeVisible());
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));

    await waitFor(() => expect(screen.getByText('Groceries')).toBeVisible());
    expect(screen.queryByText("Couldn't load your categories.")).not.toBeInTheDocument();
    expect(screen.queryByText('Add a category first.')).not.toBeInTheDocument();
});

it('has no Track choice without accounts', async () => {
    mockedGetAllCategories.mockResolvedValue({
        data: { allCategories: [{ id: 1, name: 'Groceries', type: 'EXPENSES', color: 'blue', icon: null }] },
    });

    render(<GoalForm open goal={null} onClose={jest.fn()} onSaved={jest.fn()} />);

    await waitFor(() => expect(screen.getByText('Groceries')).toBeVisible());
    expect(screen.queryByRole('radiogroup', { name: 'Track' })).not.toBeInTheDocument();
});

it('starts a new goal on accounts once there are some, and sends the ones picked', async () => {
    const onSaved = jest.fn();
    mockedCreateGoal.mockResolvedValue(goal({ accounts: [{ id: 6, name: 'Rainy day', kind: 'savings' }] }));
    mockedGetGoalBalance.mockResolvedValue(48000);

    render(<GoalForm open goal={null} accounts={accounts} onClose={jest.fn()} onSaved={onSaved} />);

    expect(screen.getByRole('radio', { name: 'Accounts' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByText("A total to reach in some accounts by a day. What's in them already counts.")).toBeVisible();
    // Categories aren't asked for until they're picked from
    expect(mockedGetAllCategories).not.toHaveBeenCalled();

    fill();
    expect(screen.getByRole('button', { name: 'Create goal' })).toBeDisabled();

    fireEvent.click(screen.getByRole('checkbox', { name: 'Rainy day' }));
    fireEvent.click(screen.getByRole('checkbox', { name: 'Index fund' }));
    expect(screen.getByRole('checkbox', { name: 'Rainy day' })).toHaveAttribute('aria-checked', 'true');
    // The server's figure for the accounts, the way the goal's progress will add them up
    await waitFor(() => expect(screen.getByText('They hold', { exact: false })).toHaveTextContent('They hold AED 48,000 now.'));
    expect(mockedGetGoalBalance).toHaveBeenLastCalledWith([6, 8], 'accounts');

    fireEvent.click(screen.getByRole('button', { name: 'Create goal' }));

    await waitFor(() => expect(onSaved).toHaveBeenCalled());
    expect(mockedCreateGoal).toHaveBeenCalledWith(
        { name: 'Rainy day fund', amount: 50000, dueOn: '2099-12-31', accountIds: [6, 8] },
        expect.any(String),
    );
});

it('says what a debt owes, from the server', async () => {
    mockedGetGoalBalance.mockResolvedValue(-40000);
    render(<GoalForm open goal={null} accounts={accounts} onClose={jest.fn()} onSaved={jest.fn()} />);

    fireEvent.click(screen.getByRole('checkbox', { name: 'Car loan' }));

    await waitFor(() => expect(screen.getByText('It owes', { exact: false })).toHaveTextContent('It owes AED 40,000 now.'));
    expect(mockedGetGoalBalance).toHaveBeenCalledWith([9], 'accounts');
});

it('tracks categories instead when switched', async () => {
    mockedGetAllCategories.mockResolvedValue({ data: { allCategories: [{ id: 2, name: 'Saving', type: 'SAVINGS', color: 'green', icon: null }] } });
    mockedGetGoalBalance.mockResolvedValue(20000);
    mockedCreateGoal.mockResolvedValue(goal({ accounts: [] }));

    render(<GoalForm open goal={null} accounts={accounts} onClose={jest.fn()} onSaved={jest.fn()} />);
    fill();
    fireEvent.click(screen.getByRole('checkbox', { name: 'Rainy day' }));
    fireEvent.click(screen.getByRole('radio', { name: 'Categories' }));

    await waitFor(() => expect(screen.getByRole('button', { name: 'Saving' })).toBeVisible());
    expect(screen.queryByRole('checkbox', { name: 'Rainy day' })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Saving' }));
    fireEvent.click(screen.getByRole('button', { name: 'Create goal' }));

    await waitFor(() => expect(mockedCreateGoal).toHaveBeenCalled());
    expect(mockedGetGoalBalance).toHaveBeenLastCalledWith([2], 'categories');
    expect(mockedCreateGoal).toHaveBeenCalledWith(
        { name: 'Rainy day fund', amount: 50000, dueOn: '2099-12-31', categoryIds: [2] },
        expect.any(String),
    );
});

it('edits a goal over accounts on its accounts, a closed one it counts included', async () => {
    const onSaved = jest.fn();
    const editing = goal({
        accounts: [
            { id: 6, name: 'Rainy day', kind: 'savings' },
            { id: 4, name: 'Old savings', kind: 'savings' },
        ],
    });
    mockedUpdateGoal.mockResolvedValue(editing);

    render(<GoalForm open goal={editing} accounts={accounts} onClose={jest.fn()} onSaved={onSaved} />);

    expect(screen.getByRole('radio', { name: 'Accounts' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByRole('checkbox', { name: 'Rainy day' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByRole('checkbox', { name: 'Old savings' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByRole('checkbox', { name: 'Everyday' })).toHaveAttribute('aria-checked', 'false');

    fireEvent.click(screen.getByRole('checkbox', { name: 'Old savings' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save goal' }));

    await waitFor(() => expect(onSaved).toHaveBeenCalled());
    expect(mockedUpdateGoal).toHaveBeenCalledWith(1, { name: 'Rainy day fund', amount: 50000, dueOn: '2099-12-31', accountIds: [6] });
});

it('keeps a goal over categories on its categories', async () => {
    mockedGetAllCategories.mockResolvedValue({ data: { allCategories: [{ id: 2, name: 'Saving', type: 'SAVINGS', color: 'green', icon: null }] } });
    mockedGetGoalBalance.mockResolvedValue(20000);

    render(
        <GoalForm
            open
            goal={goal({ accounts: [], categories: [{ id: 2, name: 'Saving', type: 'SAVINGS', color: 'green', icon: null }] })}
            accounts={accounts}
            onClose={jest.fn()}
            onSaved={jest.fn()}
        />,
    );

    expect(screen.getByRole('radio', { name: 'Categories' })).toHaveAttribute('aria-checked', 'true');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Saving' })).toHaveAttribute('aria-pressed', 'true'));
});
