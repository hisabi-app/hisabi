import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import * as React from 'react';

import TransactionRow from '../TransactionRow';
import type { Transaction } from '../types';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }: { children?: React.ReactNode }) => <a {...props}>{children}</a>,
}));

afterEach(cleanup);

const groceries = { id: 1, name: 'Groceries', type: 'EXPENSES', color: 'green', icon: 'ShoppingCart' };

const transaction = (overrides: Partial<Transaction> = {}): Transaction => ({
    id: 1,
    amount: 120,
    note: null,
    created_at: '2026-12-03',
    brand: { id: 10, name: 'Carrefour', category: groceries },
    direction: 'out',
    account: { id: 3, name: 'Everyday', kind: 'current' },
    ...overrides,
});

it('says the category, the account and the day under the brand', () => {
    render(<TransactionRow transaction={transaction()} />);

    expect(screen.getByText('Groceries · Everyday · 3 Dec')).toBeVisible();
    expect(screen.getByText('120.00')).toBeVisible();
});

it('leaves the account out when the transaction has none', () => {
    render(<TransactionRow transaction={transaction({ account: null })} />);

    expect(screen.getByText('Groceries · 3 Dec')).toBeVisible();
});

it('shows money that came in with a plus, even on a spending brand', () => {
    render(<TransactionRow transaction={transaction({ direction: 'in' })} />);

    expect(screen.getByText('+120.00')).toHaveClass('text-success');
});

it('keeps asking for a category, then says the rest', () => {
    const onChooseCategory = jest.fn();
    render(<TransactionRow transaction={transaction({ brand: { id: 10, name: 'New shop', category: null } })} onChooseCategory={onChooseCategory} />);

    fireEvent.click(screen.getByRole('button', { name: 'Choose a category' }));

    expect(onChooseCategory).toHaveBeenCalled();
    expect(screen.getByText(/· Everyday · 3 Dec/)).toBeVisible();
});

it('links to the transactions without a brand', () => {
    render(<TransactionRow transaction={transaction({ brand: { id: null, name: 'No brand', category: null }, account: null })} />);

    expect(screen.getByRole('link', { name: 'Choose a brand' })).toHaveAttribute('href', '/transactions?brand=none');
});

it('shows the account and day inside a category’s own detail', () => {
    render(<TransactionRow transaction={transaction()} hideCategory />);

    expect(screen.getByText('Everyday · 3 Dec')).toBeVisible();
});
