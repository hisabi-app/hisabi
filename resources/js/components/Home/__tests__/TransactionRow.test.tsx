import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import * as React from 'react';

import type { TransferInfo } from '@/components/Transfers/types';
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

it('says the currency of an amount on an account in another one', () => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    render(<TransactionRow transaction={transaction({ amount: 45, account: { id: 12, name: 'Wise', kind: 'current', currency: 'USD' } })} />);

    expect(screen.getByText('45.00')).toHaveTextContent(/^USD\s?45.00$/);
    cleanup();

    render(<TransactionRow transaction={transaction({ account: { id: 3, name: 'Everyday', kind: 'current', currency: 'AED' } })} />);
    expect(screen.getByText('120.00')).toHaveTextContent(/^120.00$/);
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

const cardPayment: TransferInfo = {
    id: 12,
    label: 'Card payment',
    from: { id: 3, name: 'Everyday', kind: 'current' },
    to: { id: 5, name: 'Travel card', kind: 'credit_card' },
    out_transaction_id: 991,
    in_transaction_id: 992,
    amount: 2900,
    received_amount: 2900,
    waiting: false,
    untracked: false,
};

const leg = (transfer: Partial<TransferInfo> = {}, overrides: Partial<Transaction> = {}): Transaction =>
    transaction({
        id: 991,
        amount: 2900,
        created_at: '2026-12-01',
        brand: { id: null, name: 'Transfer', category: null },
        transfer: { ...cardPayment, ...transfer },
        ...overrides,
    });

it('shows a transfer as one row: both accounts, its label and day, and the amount muted with no sign', () => {
    render(<TransactionRow transaction={leg()} />);

    expect(screen.getByText('Everyday → Travel card')).toBeVisible();
    expect(screen.getByText('Card payment · 1 Dec')).toBeVisible();
    expect(screen.getByText('2,900.00')).toHaveClass('text-muted-foreground');
    expect(screen.getByRole('img', { name: 'Transfer' })).toBeVisible();
    // Never "Choose a brand": a leg has none on purpose
    expect(screen.queryByText('Choose a brand')).not.toBeInTheDocument();
});

it('keeps the plus off money that moved in', () => {
    render(<TransactionRow transaction={leg({}, { id: 992, direction: 'in' })} />);

    expect(screen.getByText('2,900.00')).not.toHaveClass('text-success');
});

it('names a side you don’t track', () => {
    render(<TransactionRow transaction={leg({ label: 'Transfer', to: null, in_transaction_id: null, untracked: true })} />);

    expect(screen.getByText('Everyday → an account you don’t track')).toBeVisible();
    expect(screen.getByText('Transfer · 1 Dec')).toBeVisible();
});

it('asks where a waiting leg went, and opens it', () => {
    const onOpenTransfer = jest.fn();
    const waiting = leg({ id: null, label: 'Transfer', to: null, in_transaction_id: null, waiting: true });
    render(<TransactionRow transaction={waiting} onOpenTransfer={onOpenTransfer} />);

    expect(screen.getByText('From Everyday')).toBeVisible();
    expect(screen.getByText('Where did it go?')).toHaveClass('text-info');

    fireEvent.click(screen.getByRole('button', { name: /From Everyday/ }));

    expect(onOpenTransfer).toHaveBeenCalledWith(waiting);
});

it('asks where a waiting leg came from', () => {
    render(
        <TransactionRow
            transaction={leg(
                {
                    id: null,
                    label: 'Transfer',
                    from: null,
                    to: { id: 6, name: 'Rainy day', kind: 'savings' },
                    out_transaction_id: null,
                    waiting: true,
                },
                { id: 995, direction: 'in', account: { id: 6, name: 'Rainy day', kind: 'savings' } },
            )}
        />,
    );

    expect(screen.getByText('To Rainy day')).toBeVisible();
    expect(screen.getByText('Where did it come from?')).toBeVisible();
    // Without a way to open it, the row isn't a button
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
});
