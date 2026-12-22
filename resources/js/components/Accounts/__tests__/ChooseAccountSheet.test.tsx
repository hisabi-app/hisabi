import { afterEach, beforeEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { AccountRequestError, addAccountNumber, createAccount } from '@/Api/accounts';
import type { NavAccount } from '@/components/Shell/navigation';
import ChooseAccountSheet from '../ChooseAccountSheet';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api/accounts', () => {
    const actual = jest.requireActual<typeof import('@/Api/accounts')>('@/Api/accounts');

    return { ...actual, addAccountNumber: jest.fn(), createAccount: jest.fn(), assignPastTransactions: jest.fn() };
});

const mockedAdd = addAccountNumber as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedCreate = createAccount as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

const accounts: NavAccount[] = [
    { id: 3, name: 'Everyday', kind: 'current', group: 'cash', shown: 12410.4, is_debt: false, attention: false },
    { id: 7, name: 'Travel card', kind: 'credit_card', group: 'cards', shown: 3240, is_debt: true, attention: false },
];

const number = { number: '1234', transactions: 3, brand: 'Carrefour', created_at: '2026-12-03' };

beforeEach(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
});

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
});

it('lists the open accounts with what they hold, or what’s owed', () => {
    render(<ChooseAccountSheet number={number} accounts={accounts} onClose={jest.fn()} onDone={jest.fn()} />);

    expect(screen.getByText('Card ending 1234')).toBeVisible();
    expect(screen.getByText(/3 transactions · latest 3 Dec/)).toBeVisible();
    expect(screen.getByRole('button', { name: /Everyday/ })).toHaveTextContent('12,410.40');
    expect(screen.getByRole('button', { name: /Travel card/ })).toHaveTextContent('Owed 3,240.00');
    expect(screen.getByRole('button', { name: 'New account' })).toBeVisible();
});

it('adds the number to the account picked', async () => {
    const onDone = jest.fn();
    mockedAdd.mockResolvedValue({ account: accounts[0], moved: 3 });
    render(<ChooseAccountSheet number={number} accounts={accounts} onClose={jest.fn()} onDone={onDone} />);

    fireEvent.click(screen.getByRole('button', { name: /Everyday/ }));

    await waitFor(() => expect(onDone).toHaveBeenCalled());
    expect(mockedAdd).toHaveBeenCalledWith(3, '1234');
});

it('says why when the number can’t join that account', async () => {
    const onDone = jest.fn();
    mockedAdd.mockRejectedValue(new AccountRequestError('Invalid', 422, { number: ['1234 is on Savings already.'] }));
    render(<ChooseAccountSheet number={number} accounts={accounts} onClose={jest.fn()} onDone={onDone} />);

    fireEvent.click(screen.getByRole('button', { name: /Travel card/ }));

    await waitFor(() => expect(screen.getByText('1234 is on Savings already.')).toBeVisible());
    expect(onDone).not.toHaveBeenCalled();
});

it('starts a new account with the number already in it', async () => {
    const onDone = jest.fn();
    mockedCreate.mockResolvedValue({
        account: { id: 9, name: 'New card', kind: 'credit_card', numbers: ['1234'] },
        past: { count: 0, elsewhere: 0 },
    });
    render(<ChooseAccountSheet number={number} accounts={accounts} onClose={jest.fn()} onDone={onDone} />);

    fireEvent.click(screen.getByRole('button', { name: 'New account' }));
    await waitFor(() => expect(screen.getByRole('button', { name: /Credit card/ })).toBeVisible());
    fireEvent.click(screen.getByRole('button', { name: /Credit card/ }));

    expect(screen.getByRole('button', { name: 'Remove 1234' })).toBeVisible();

    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'New card' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add account' }));

    await waitFor(() => expect(onDone).toHaveBeenCalled());
    expect(mockedCreate).toHaveBeenCalledWith(expect.objectContaining({ numbers: ['1234'], kind: 'credit_card' }));
});
