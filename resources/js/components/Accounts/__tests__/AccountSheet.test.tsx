import { afterEach, beforeAll, beforeEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { AccountRequestError, assignPastTransactions, createAccount, updateAccount } from '@/Api/accounts';
import { getCurrencies } from '@/Api/currencies';
import AccountSheet from '../AccountSheet';
import type { Account } from '../types';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api/accounts', () => {
    const actual = jest.requireActual<typeof import('@/Api/accounts')>('@/Api/accounts');

    return { ...actual, createAccount: jest.fn(), updateAccount: jest.fn(), assignPastTransactions: jest.fn() };
});

jest.mock('@/Api/currencies', () => ({ getCurrencies: jest.fn() }));

const mockedCreate = createAccount as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedUpdate = updateAccount as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedCurrencies = getCurrencies as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedAssign = assignPastTransactions as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

const saved = { id: 9, name: 'Travel card', kind: 'credit_card', numbers: ['9081'] } as Account;

// Radix's select scrolls its first option into view, which jsdom can't
beforeAll(() => {
    Element.prototype.scrollIntoView = jest.fn() as unknown as typeof Element.prototype.scrollIntoView;
});

beforeEach(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    mockedCurrencies.mockResolvedValue({ main: 'AED', options: ['AED', 'USD', 'EUR', 'KWD'], typed: [] });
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

it('offers an other asset with its hint, asks for its value as you know it, and adds it with no numbers', async () => {
    mockedCreate.mockResolvedValue({ account: { ...saved, kind: 'other', numbers: [] }, past: { count: 0, elsewhere: 0 } });
    render(<AccountSheet open account={null} onClose={jest.fn()} onSaved={jest.fn()} />);

    const other = screen.getByRole('button', { name: /Other asset/ });
    expect(other).toHaveTextContent('Paid ahead, deposits, money lent');
    fireEvent.click(other);

    expect(screen.getByLabelText('Name')).toHaveAttribute('placeholder', 'e.g. Rent deposit');
    expect(screen.queryByLabelText('Card and account numbers in SMS')).not.toBeInTheDocument();
    expect(screen.queryByLabelText('Due day')).not.toBeInTheDocument();
    expect(screen.getByText('Value on')).toBeVisible();
    expect(screen.getByText(/As you know it/)).toBeVisible();

    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Rent deposit' } });
    fireEvent.change(screen.getByLabelText('Value (AED)'), { target: { value: '5000' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add account' }));

    await waitFor(() => expect(mockedCreate).toHaveBeenCalled());
    expect(mockedCreate.mock.calls[0][0]).toEqual(
        expect.objectContaining({ name: 'Rent deposit', kind: 'other', numbers: [], balance: 5000, due_day: null }),
    );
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

const everyday = {
    id: 3,
    name: 'Everyday',
    kind: 'current',
    group: 'cash',
    currency: 'AED',
    numbers: ['5678'],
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
} as Account;

const pickCurrency = (code: string) => {
    fireEvent.keyDown(screen.getByLabelText('Currency'), { key: 'Enter' });
    fireEvent.click(screen.getByRole('option', { name: new RegExp(`^${code}`) }));
};

it('starts a new account in the app’s currency, and adds it in another one picked under More', async () => {
    mockedCreate.mockResolvedValue({ account: saved, past: { count: 0, elsewhere: 0 } });
    render(<AccountSheet open account={null} onClose={jest.fn()} onSaved={jest.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: /Current/ }));
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Wise' } });

    // Most accounts are in the app's currency: the choice waits under More
    expect(screen.queryByLabelText('Currency')).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'More' }));

    expect(screen.getByLabelText('Currency')).toHaveTextContent('AED');
    await waitFor(() => expect(mockedCurrencies).toHaveBeenCalled());

    pickCurrency('USD');
    expect(screen.getByLabelText('Currency')).toHaveTextContent('USD');
    // The starting balance is in it too
    fireEvent.change(screen.getByLabelText('Balance (USD)'), { target: { value: '18400' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add account' }));

    await waitFor(() => expect(mockedCreate).toHaveBeenCalled());
    expect(mockedCreate.mock.calls[0][0]).toEqual(expect.objectContaining({ name: 'Wise', currency: 'USD', balance: 18400 }));
});

it('sends the app’s currency for a new account left as it is', async () => {
    mockedCreate.mockResolvedValue({ account: saved, past: { count: 0, elsewhere: 0 } });
    startCard();
    fireEvent.click(screen.getByRole('button', { name: 'Add account' }));

    await waitFor(() => expect(mockedCreate).toHaveBeenCalled());
    expect(mockedCreate.mock.calls[0][0]).toEqual(expect.objectContaining({ currency: 'AED' }));
});

it('opens More on an account in another currency, and leaves its currency out of a save that keeps it', async () => {
    mockedUpdate.mockResolvedValue({ account: everyday, past: { count: 0, elsewhere: 0 } });
    render(<AccountSheet open account={{ ...everyday, currency: 'USD' }} onClose={jest.fn()} onSaved={jest.fn()} />);

    expect(screen.getByLabelText('Currency')).toHaveTextContent('USD');
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Wise' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalled());
    expect(mockedUpdate.mock.calls[0][1]).not.toHaveProperty('currency');
});

it('can’t change the currency once the account has transactions', () => {
    render(<AccountSheet open account={everyday} hasTransactions onClose={jest.fn()} onSaved={jest.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'More' }));

    expect(screen.getByLabelText('Currency')).toBeDisabled();
    expect(screen.getByText('Can’t change once it has transactions')).toBeVisible();
});

it('changes an account’s currency while it has no transactions, and says why the server refused it', async () => {
    mockedUpdate.mockRejectedValue(new AccountRequestError('Invalid', 422, { currency: ['Everyday has transactions in AED.'] }));
    render(<AccountSheet open account={everyday} onClose={jest.fn()} onSaved={jest.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'More' }));

    expect(screen.getByLabelText('Currency')).toBeEnabled();
    await waitFor(() => expect(mockedCurrencies).toHaveBeenCalled());
    pickCurrency('EUR');
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    expect(await screen.findByText('Everyday has transactions in AED.')).toBeVisible();
    expect(mockedUpdate.mock.calls[0][1]).toEqual(expect.objectContaining({ currency: 'EUR' }));
});

it('keeps the account’s own currency as the choice when the list can’t be loaded', async () => {
    mockedCurrencies.mockRejectedValue(new Error('network error'));
    render(<AccountSheet open account={{ ...everyday, currency: 'USD' }} onClose={jest.fn()} onSaved={jest.fn()} />);

    await waitFor(() => expect(mockedCurrencies).toHaveBeenCalled());
    fireEvent.keyDown(screen.getByLabelText('Currency'), { key: 'Enter' });

    expect(screen.getAllByRole('option').map((option) => option.textContent)).toEqual([expect.stringMatching(/^USD/)]);
});
