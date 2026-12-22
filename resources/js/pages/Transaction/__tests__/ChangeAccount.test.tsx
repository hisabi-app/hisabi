import { afterEach, beforeAll, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { changeTransactionsAccount } from '@/Api';
import ChangeAccount, { moveLabel } from '../ChangeAccount';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: {
            nav: {
                accounts: [
                    { id: 3, name: 'Everyday', kind: 'current', group: 'cash', shown: 1200, is_debt: false, attention: false },
                    { id: 7, name: 'Travel card', kind: 'credit_card', group: 'cards', shown: 300, is_debt: true, attention: false },
                ],
            },
        },
    }),
}));

jest.mock('@/Api', () => ({ changeTransactionsAccount: jest.fn() }));

const mockedChange = changeTransactionsAccount as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

// Radix's select scrolls its first option into view, which jsdom can't
beforeAll(() => {
    Element.prototype.scrollIntoView = jest.fn() as unknown as typeof Element.prototype.scrollIntoView;
});

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
});

const pick = (name: string) => {
    fireEvent.keyDown(screen.getByLabelText('Account'), { key: 'Enter' });
    fireEvent.click(screen.getByRole('option', { name }));
};

it('says how many will move', () => {
    expect(moveLabel(1)).toBe('Move 1 transaction');
    expect(moveLabel(3)).toBe('Move 3 transactions');
    expect(moveLabel(1000)).toBe('Move 1,000 transactions');
});

it('waits for an account before it moves anything', () => {
    render(<ChangeAccount open transactions={[{ id: 1 }, { id: 2 }, { id: 3 }]} onMoved={jest.fn()} onClose={jest.fn()} />);

    expect(screen.getByRole('button', { name: 'Move 3 transactions' })).toBeDisabled();
});

it('moves them all to the account picked, and hands back the changed rows', async () => {
    const moved = [{ id: 1 }, { id: 2 }];
    const onMoved = jest.fn();
    mockedChange.mockResolvedValue(moved);
    render(<ChangeAccount open transactions={[{ id: 1 }, { id: 2 }]} onMoved={onMoved} onClose={jest.fn()} />);

    pick('Travel card');
    fireEvent.click(screen.getByRole('button', { name: 'Move 2 transactions' }));

    await waitFor(() => expect(onMoved).toHaveBeenCalledWith(moved));
    expect(mockedChange).toHaveBeenCalledWith([1, 2], 7);
});

it('takes them off their account with No account', async () => {
    mockedChange.mockResolvedValue([]);
    render(<ChangeAccount open transactions={[{ id: 4 }]} onMoved={jest.fn()} onClose={jest.fn()} />);

    pick('No account');
    fireEvent.click(screen.getByRole('button', { name: 'Move 1 transaction' }));

    await waitFor(() => expect(mockedChange).toHaveBeenCalledWith([4], null));
});

it('says why when the server refuses', async () => {
    mockedChange.mockRejectedValue(new Error('Some of these transactions are gone.'));
    render(<ChangeAccount open transactions={[{ id: 4 }]} onMoved={jest.fn()} onClose={jest.fn()} />);

    pick('Everyday');
    fireEvent.click(screen.getByRole('button', { name: 'Move 1 transaction' }));

    await waitFor(() => expect(screen.getByText('Some of these transactions are gone.')).toBeVisible());
});
