import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, render, screen } from '@testing-library/react';
import * as React from 'react';

import AccountRow from '../AccountRow';
import KindTile from '../KindTile';
import type { Account } from '../types';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }: { children?: React.ReactNode }) => <a {...props}>{children}</a>,
}));

const account = (overrides: Partial<Account> = {}): Account => ({
    id: 3,
    name: 'Everyday',
    kind: 'current',
    group: 'cash',
    currency: 'AED',
    numbers: ['5678', '2468'],
    is_debt: false,
    valued_by_hand: false,
    balance: 12410,
    shown: 12410,
    credit_limit: null,
    available: null,
    statement_day: null,
    due_day: null,
    exclude_from_totals: false,
    closed_on: null,
    position: 0,
    has_checks: true,
    ...overrides,
});

afterEach(cleanup);

it('opens the account, with its first number and balance', () => {
    render(<AccountRow account={account()} />);

    expect(screen.getByRole('link')).toHaveAttribute('href', '/accounts/3');
    expect(screen.getByText('Everyday')).toBeVisible();
    expect(screen.getByText('••5678')).toBeVisible();
    expect(screen.getByText('12,410.00')).toBeVisible();
    expect(screen.getByRole('img', { name: 'Current' })).toBeVisible();
});

it('shows what a card owes, with its next due date', () => {
    render(
        <AccountRow
            account={account({ kind: 'credit_card', group: 'cards', is_debt: true, balance: -3240, shown: 3240, numbers: ['9081'], due_day: 5 })}
            today={new Date(2026, 11, 22)}
        />,
    );

    expect(screen.getByText('3,240.00')).toBeVisible();
    expect(screen.getByText('Due 5 Jan')).toBeVisible();
});

it('says when an account is left out of net worth', () => {
    render(<AccountRow account={account({ kind: 'property', numbers: [], exclude_from_totals: true })} />);

    expect(screen.getByText('Not in net worth')).toBeVisible();
});

it('says how far off the bank is in warning text, and opens the account at that check', () => {
    render(<AccountRow account={account({ off_by: { difference: -23.4, day: '2026-12-03', check_id: 12 }, exclude_from_totals: true })} />);

    expect(screen.getByText('Off by 23.40')).toHaveClass('text-warning');
    expect(screen.getByText('Not in net worth')).toBeVisible();
    expect(screen.queryByText('••5678')).not.toBeInTheDocument();
    expect(screen.getByRole('link')).toHaveAttribute('href', '/accounts/3?check=12');
});

it('shows a card’s payment due soon in place of its due day', () => {
    render(
        <AccountRow
            account={account({
                kind: 'credit_card',
                group: 'cards',
                is_debt: true,
                balance: -3240,
                shown: 3240,
                numbers: ['9081'],
                due_day: 5,
                due: { amount: 2960, on: '2027-01-05' },
            })}
            today={new Date(2026, 11, 22)}
        />,
    );

    expect(screen.getByText('2,960.00 due 5 Jan')).not.toHaveClass('text-warning');
    expect(screen.queryByText('Due 5 Jan')).not.toBeInTheDocument();
    expect(screen.getByRole('link')).toHaveAttribute('href', '/accounts/3');
});

it('draws the kind on ink, never a category color', () => {
    render(<KindTile kind="loan" />);

    const tile = screen.getByRole('img', { name: 'Loan' });
    expect(tile).toHaveClass('bg-primary');
    expect(tile).not.toHaveAttribute('style');
});
