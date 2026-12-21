import { afterEach, beforeEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { AccountRequestError, assignPastTransactions, createAccount } from '@/Api/accounts';
import AccountSheet from '../AccountSheet';
import type { Account } from '../types';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api/accounts', () => {
    const actual = jest.requireActual<typeof import('@/Api/accounts')>('@/Api/accounts');

    return { ...actual, createAccount: jest.fn(), updateAccount: jest.fn(), assignPastTransactions: jest.fn() };
});

const mockedCreate = createAccount as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedAssign = assignPastTransactions as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

const saved = { id: 9, name: 'Travel card', kind: 'credit_card', numbers: ['9081'] } as Account;

beforeEach(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
});

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
});

const startCard = () => {
    render(<AccountSheet open account={null} onClose={jest.fn()} onSaved={jest.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: /Credit card/ }));
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Travel card' } });
};

const typeNumber = (value: string) => {
    const input = screen.getByLabelText('Card and account numbers in SMS');
    fireEvent.change(input, { target: { value } });
    fireEvent.keyDown(input, { key: 'Enter' });
};

it('asks for the kind first, then only that kind’s fields', () => {
    startCard();

    expect(screen.getByLabelText('Credit limit')).toBeVisible();
    expect(screen.getByLabelText('Statement day')).toBeVisible();
    expect(screen.getByLabelText('Due day')).toBeVisible();
    expect(screen.getByText('Owed on')).toBeVisible();
});

it('turns typed numbers into chips, and says when one isn’t a number an SMS shows', () => {
    startCard();

    typeNumber('9081');
    expect(screen.getByRole('button', { name: 'Remove 9081' })).toBeVisible();

    typeNumber('68');
    expect(screen.getByText('Use the 3 to 6 digits the SMS shows, like 5678.')).toBeVisible();

    fireEvent.click(screen.getByRole('button', { name: 'Remove 9081' }));
    expect(screen.queryByRole('button', { name: 'Remove 9081' })).not.toBeInTheDocument();
});

it('shows the server’s word when a number is another account’s', async () => {
    mockedCreate.mockRejectedValue(new AccountRequestError('The given data was invalid.', 422, { numbers: ['9081 is on Everyday already.'] }));
    startCard();
    typeNumber('9081');

    fireEvent.click(screen.getByRole('button', { name: 'Add account' }));

    await waitFor(() => expect(screen.getByText('9081 is on Everyday already.')).toBeVisible());
});

it('offers the earlier transactions its numbers name, and moves them on a yes', async () => {
    const onSaved = jest.fn();
    mockedCreate.mockResolvedValue({ account: saved, past: { count: 1732, elsewhere: 12 } });
    mockedAssign.mockResolvedValue({ moved: 1732, account: saved });

    render(<AccountSheet open account={null} onClose={jest.fn()} onSaved={onSaved} />);
    fireEvent.click(screen.getByRole('button', { name: /Credit card/ }));
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Travel card' } });
    typeNumber('9081');
    fireEvent.change(screen.getByLabelText('Owed on'), { target: { value: '2026-12-01' } });
    fireEvent.change(screen.getByLabelText('Owed (AED)'), { target: { value: '3240' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add account' }));

    await waitFor(() => expect(screen.getByRole('button', { name: 'Put them on it' })).toBeVisible());
    expect(mockedCreate).toHaveBeenCalledWith(
        expect.objectContaining({ name: 'Travel card', kind: 'credit_card', numbers: ['9081'], balance: 3240, on: '2026-12-01', due_day: null }),
    );
    expect(screen.getByText(/1,732 earlier transactions/)).toBeVisible();
    expect(screen.getByText('12 are on other accounts and stay there.')).toBeVisible();

    fireEvent.click(screen.getByRole('button', { name: 'Put them on it' }));

    await waitFor(() => expect(onSaved).toHaveBeenCalledWith(saved));
    expect(mockedAssign).toHaveBeenCalledWith(9);
});

it('sends the time with a balance typed for today, so a later transaction that day still counts', async () => {
    mockedCreate.mockResolvedValue({ account: saved, past: { count: 0, elsewhere: 0 } });
    startCard();
    typeNumber('9081');
    fireEvent.change(screen.getByLabelText('Owed (AED)'), { target: { value: '100' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add account' }));

    await waitFor(() => expect(mockedCreate).toHaveBeenCalled());
    expect(mockedCreate.mock.calls[0][0]).toEqual(expect.objectContaining({ time: expect.stringMatching(/^\d{2}:\d{2}:\d{2}$/) }));
});

it('sends no time for a balance typed on an earlier day', async () => {
    mockedCreate.mockResolvedValue({ account: saved, past: { count: 0, elsewhere: 0 } });
    startCard();
    typeNumber('9081');
    fireEvent.change(screen.getByLabelText('Owed on'), { target: { value: '2026-12-01' } });
    fireEvent.change(screen.getByLabelText('Owed (AED)'), { target: { value: '100' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add account' }));

    await waitFor(() => expect(mockedCreate).toHaveBeenCalled());
    expect(mockedCreate.mock.calls[0][0]).not.toHaveProperty('time');
});
