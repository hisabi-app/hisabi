import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { updateTransaction } from '@/Api';
import Edit, { type EditableTransaction } from '../Edit';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: { nav: { accounts: [{ id: 3, name: 'Everyday', kind: 'current', group: 'cash', shown: 1200, is_debt: false, attention: false }] } },
    }),
}));

jest.mock('@/Api', () => ({ updateTransaction: jest.fn(), deleteTransaction: jest.fn() }));

const mockedUpdate = updateTransaction as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
    jest.useRealTimers();
});

const brand = { id: 10, name: 'Carrefour', category: { id: 1, name: 'Groceries', type: 'EXPENSES' } };

const transaction = (overrides: Partial<EditableTransaction> = {}): EditableTransaction => ({
    id: 5,
    amount: 120,
    created_at: '2026-12-03',
    note: null,
    brand,
    direction: 'out',
    account: { id: 3, name: 'Everyday', kind: 'current' },
    ...overrides,
});

const open = (value: EditableTransaction) =>
    render(<Edit transaction={value} brands={[brand]} onUpdate={jest.fn()} onDelete={jest.fn()} onClose={jest.fn()} />);

it('starts from the transaction’s own direction and account', () => {
    open(transaction({ direction: 'in' }));

    expect(screen.getByRole('radio', { name: 'Income' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByLabelText('Account')).toHaveTextContent('Everyday');
});

it('sends only what changed, so an untouched account is left as it is', async () => {
    mockedUpdate.mockResolvedValue({ data: { transaction: { id: 5 } } });
    open(transaction());

    fireEvent.click(screen.getByRole('radio', { name: 'Income' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalled());
    expect(mockedUpdate.mock.calls[0][0]).toEqual(expect.objectContaining({ id: 5, direction: 'in', accountId: undefined }));
});

it('keeps a closed account pickable for the transaction on it', () => {
    open(transaction({ account: { id: 9, name: 'Old card', kind: 'credit_card' } }));

    expect(screen.getByLabelText('Account')).toHaveTextContent('Old card');
});

it('opens a refund (B5) as Income with a positive amount, and saves it with no direction so it stays a refund', async () => {
    mockedUpdate.mockResolvedValue({ data: { transaction: { id: 5 } } });
    open(transaction({ amount: -45, direction: 'out' }));

    expect(screen.getByRole('radio', { name: 'Income' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByLabelText(/Amount/)).toHaveValue(45);

    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalled());
    expect(mockedUpdate.mock.calls[0][0]).toEqual(expect.objectContaining({ amount: '45', direction: undefined }));
});

it('sends a time when the date is changed to today (B6)', async () => {
    jest.useFakeTimers().setSystemTime(new Date(2026, 11, 20, 14, 30, 0));
    mockedUpdate.mockResolvedValue({ data: { transaction: { id: 5 } } });
    open(transaction({ created_at: '2026-12-03' }));

    fireEvent.change(screen.getByLabelText('Date'), { target: { value: '2026-12-20' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    jest.useRealTimers();

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalled());
    expect(mockedUpdate.mock.calls[0][0]).toEqual(expect.objectContaining({ createdAt: '2026-12-20 14:30:00' }));
});

it('leaves an unchanged date date-only, even when it is today (B6)', async () => {
    jest.useFakeTimers().setSystemTime(new Date(2026, 11, 3, 14, 30, 0));
    mockedUpdate.mockResolvedValue({ data: { transaction: { id: 5 } } });
    open(transaction({ created_at: '2026-12-03' }));

    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    jest.useRealTimers();

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalled());
    expect(mockedUpdate.mock.calls[0][0]).toEqual(expect.objectContaining({ createdAt: '2026-12-03' }));
});
