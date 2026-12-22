import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import type { Transaction } from '@/components/Home/types';
import { dismissTransfer, linkTransfer, TransferRequestError } from '@/Api/transfers';
import TransferSuggestions from '../TransferSuggestions';
import type { TransferPair } from '../types';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({ router: { reload: jest.fn() } }));

jest.mock('@/Api/transfers', () => {
    const actual = jest.requireActual<typeof import('@/Api/transfers')>('@/Api/transfers');

    return { ...actual, linkTransfer: jest.fn(), dismissTransfer: jest.fn() };
});

const mockedLink = linkTransfer as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedDismiss = dismissTransfer as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
    jest.useRealTimers();
});

// This year's, so the rows leave the year out whenever the suite runs
const year = new Date().getFullYear();
const everyday = { id: 3, name: 'Everyday', kind: 'current' as const };
const rainyDay = { id: 6, name: 'Rainy day', kind: 'savings' as const };
const card = { id: 5, name: 'Travel card', kind: 'credit_card' as const };

const row = (overrides: Partial<Transaction>): Transaction => ({
    id: 1,
    amount: 2000,
    note: null,
    created_at: `${year}-12-01`,
    brand: { id: 4, name: 'NBD transfer', category: null },
    direction: 'out',
    account: everyday,
    transfer: null,
    ...overrides,
});

const pairs: TransferPair[] = [
    { out: row({ id: 1 }), in: row({ id: 2, direction: 'in', account: rainyDay, created_at: `${year}-12-03` }) },
    { out: row({ id: 7, amount: 2900 }), in: row({ id: 8, amount: 2900, direction: 'in', account: card }) },
];

it('lists each pair with its accounts, amount and days', () => {
    render(<TransferSuggestions pairs={pairs} onClose={jest.fn()} onChanged={jest.fn()} />);

    expect(screen.getByText('Everyday → Rainy day')).toBeVisible();
    expect(screen.getByText('2,000.00')).toBeVisible();
    expect(screen.getByText('Out 1 Dec · in 3 Dec')).toBeVisible();
    expect(screen.getByText('Everyday → Travel card')).toBeVisible();
    expect(screen.getByText('1 Dec')).toBeVisible();
    expect(screen.getAllByRole('button', { name: 'Link' })).toHaveLength(2);
    expect(screen.getAllByRole('button', { name: 'Not a transfer' })).toHaveLength(2);
});

it('links a pair, checks it off, and lets the page know', async () => {
    jest.useFakeTimers();
    mockedLink.mockResolvedValue({ transactions: [] });
    const onChanged = jest.fn();
    render(<TransferSuggestions pairs={pairs} onClose={jest.fn()} onChanged={onChanged} />);

    fireEvent.click(screen.getAllByRole('button', { name: 'Link' })[0]);
    await act(async () => {});

    expect(mockedLink).toHaveBeenCalledWith(1, 2);
    expect(onChanged).toHaveBeenCalled();
    expect(screen.getByText('Linked')).toBeVisible();

    // Once it has slid out, it's gone and the other stays
    act(() => {
        jest.advanceTimersByTime(800);
    });
    expect(screen.queryByText('Everyday → Rainy day')).not.toBeInTheDocument();
    expect(screen.getByText('Everyday → Travel card')).toBeVisible();
});

it('remembers a pair that isn’t a transfer, and says so when all are checked', async () => {
    jest.useFakeTimers();
    mockedDismiss.mockResolvedValue({});
    mockedLink.mockResolvedValue({ transactions: [] });
    const onClose = jest.fn();
    render(<TransferSuggestions pairs={pairs} onClose={onClose} onChanged={jest.fn()} />);

    fireEvent.click(screen.getAllByRole('button', { name: 'Not a transfer' })[1]);
    await act(async () => {});
    expect(mockedDismiss).toHaveBeenCalledWith(7, 8);

    fireEvent.click(screen.getAllByRole('button', { name: 'Link' })[0]);
    await act(async () => {});
    act(() => {
        jest.advanceTimersByTime(800);
    });

    expect(screen.getByText('All checked')).toBeVisible();
    fireEvent.click(screen.getByRole('button', { name: 'Done' }));
    expect(onClose).toHaveBeenCalled();
});

it('says why a pair couldn’t be linked, and keeps it', async () => {
    mockedLink.mockRejectedValue(new TransferRequestError('Invalid', 422, { in_transaction_id: ['That one is a transfer already.'] }));
    const onChanged = jest.fn();
    render(<TransferSuggestions pairs={pairs} onClose={jest.fn()} onChanged={onChanged} />);

    fireEvent.click(screen.getAllByRole('button', { name: 'Link' })[0]);

    expect(await screen.findByText('That one is a transfer already.')).toBeVisible();
    await waitFor(() => expect(screen.getAllByRole('button', { name: 'Link' })[0]).toBeEnabled());
    expect(onChanged).not.toHaveBeenCalled();
});
