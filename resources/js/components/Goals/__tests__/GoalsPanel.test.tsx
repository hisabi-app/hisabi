import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import * as React from 'react';

import type { Goal } from '@/Utils/goals';
import GoalsPanel from '../GoalsPanel';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api/goals');
// Goals -> GoalDetail -> TransactionRow imports Link; the real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }: { children?: React.ReactNode }) => <a {...props}>{children}</a>,
}));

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

it('shows nothing with no goals and no error', () => {
    const { container } = render(<GoalsPanel goals={[]} error={false} onRetry={jest.fn()} onEdit={jest.fn()} onChange={jest.fn()} />);

    expect(container).toBeEmptyDOMElement();
});

it('keeps the last goals on screen and says a refresh failed, with a way to retry', () => {
    const onRetry = jest.fn();
    render(<GoalsPanel goals={[goal({})]} error onRetry={onRetry} onEdit={jest.fn()} onChange={jest.fn()} />);

    expect(screen.getByText('Rainy day')).toBeVisible();
    expect(screen.getByText("Couldn't load your goals.")).toBeVisible();

    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(onRetry).toHaveBeenCalledTimes(1);
});

it('says a load failed even with nothing to show yet, instead of reading as "no goals"', () => {
    render(<GoalsPanel goals={[]} error onRetry={jest.fn()} onEdit={jest.fn()} onChange={jest.fn()} />);

    expect(screen.getByText("Couldn't load your goals.")).toBeVisible();
});
