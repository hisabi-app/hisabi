import { afterEach, expect, it } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, render, screen } from '@testing-library/react';
import * as React from 'react';

import type { KioskGoal } from '@/Utils/kiosk';
import BudgetRingsCard from '../BudgetRingsCard';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

afterEach(cleanup);

const goal = (overrides: Partial<KioskGoal>): KioskGoal => ({
    id: 1,
    name: 'Rainy day',
    amount: 10000,
    progress: 6500,
    status: 'on_track',
    behindBy: 0,
    shortBy: 0,
    color: 'green',
    icon: null,
    ...overrides,
});

it('shows goals as rings with what is there and their status in words', () => {
    render(<BudgetRingsCard budgets={[]} goals={[goal({}), goal({ id: 2, name: 'New car', amount: 15000, progress: 4500, status: 'behind', behindBy: 900 })]} />);

    expect(screen.getByRole('region', { name: 'Goals' })).toBeInTheDocument();
    expect(screen.getByText('6,500 of 10,000')).toBeInTheDocument();
    expect(screen.getByText('On track')).toBeInTheDocument();
    expect(screen.getByText('Behind by 900')).toBeInTheDocument();
});

it('keeps to six rings, budgets first', () => {
    const budgets = [1, 2, 3, 4, 5].map((id) => ({
        id,
        name: `Budget ${id}`,
        amount: 1000,
        remaining: 400,
        spentPercentage: 60,
        elapsedPercentage: 50,
        status: 'on_track' as const,
        color: 'blue',
        icon: null,
    }));

    render(<BudgetRingsCard budgets={budgets} goals={[goal({}), goal({ id: 2, name: 'New car' })]} />);

    expect(screen.getByRole('region', { name: 'Budgets and goals' })).toBeInTheDocument();
    expect(screen.getByText('Rainy day')).toBeInTheDocument();
    expect(screen.queryByText('New car')).not.toBeInTheDocument();
});
