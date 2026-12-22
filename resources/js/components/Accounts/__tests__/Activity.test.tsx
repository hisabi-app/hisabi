import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { acceptBalanceCheck, AccountRequestError, addCheckDifference, deleteBalanceCheck, getAccountActivity } from '@/Api/accounts';
import Activity from '../Activity';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api/accounts', () => ({
    // The real error and its words for the screen
    ...(jest.requireActual('@/Api/accounts') as object),
    getAccountActivity: jest.fn(),
    deleteBalanceCheck: jest.fn(),
    addCheckDifference: jest.fn(),
    acceptBalanceCheck: jest.fn(),
}));
// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }: { children?: React.ReactNode }) => <a {...props}>{children}</a>,
}));

const mockedActivity = getAccountActivity as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedDelete = deleteBalanceCheck as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedDifference = addCheckDifference as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedAccept = acceptBalanceCheck as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
});

it('removes a typed balance without asking, then says so to the page', async () => {
    const onCheckRemoved = jest.fn();
    mockedActivity.mockResolvedValue({
        items: [
            { type: 'check', key: 'c-12', at: '2026-12-03T23:59:59Z', id: 12, balance: 12410, source: 'typed' },
            { type: 'check', key: 'c-13', at: '2026-12-01T10:00:00Z', id: 13, balance: 12000, source: 'sms' },
        ],
        next: null,
    });
    mockedDelete.mockResolvedValue({});

    render(<Activity accountId={3} version={0} isDebt={false} index={2} onCheckRemoved={onCheckRemoved} />);

    const remove = await screen.findByRole('button', { name: /Remove the balance of 12,410.00/ });
    // Only typed balances can be removed here
    expect(screen.getAllByRole('button', { name: /Remove the balance/ })).toHaveLength(1);

    fireEvent.click(remove);

    await waitFor(() => expect(onCheckRemoved).toHaveBeenCalled());
    expect(mockedDelete).toHaveBeenCalledWith(12);
});

it('says once that a foreign account’s activity is in its currency, and names it with the bank’s balance', async () => {
    mockedActivity.mockResolvedValue({
        items: [
            { type: 'check', key: 'c-12', at: '2026-12-03T23:59:59Z', id: 12, balance: 18400, source: 'typed' },
            {
                type: 'transaction',
                key: 't-1',
                at: '2026-12-02T10:00:00Z',
                balance_after: 18400,
                transaction: {
                    id: 1,
                    amount: 45,
                    direction: 'out',
                    created_at: '2026-12-02',
                    note: null,
                    brand: { id: 4, name: 'Amazon', category: { id: 1, name: 'Shopping', color: 'blue', icon: 'Bag', type: 'EXPENSES' } },
                    transfer: null,
                },
            },
        ],
        next: null,
    });

    render(<Activity accountId={12} version={0} isDebt={false} currency="USD" index={2} onCheckRemoved={jest.fn()} />);

    expect(await screen.findByText('In USD')).toBeVisible();
    expect(screen.getByText('USD 18,400.00')).toBeVisible();
    expect(screen.getByRole('button', { name: 'Remove the balance of USD 18,400.00 on 3 Dec' })).toBeVisible();
    // The rows themselves stay plain numbers
    expect(screen.getByText('45.00')).toBeVisible();
});

it('says nothing about the currency for an account in the app’s', async () => {
    mockedActivity.mockResolvedValue({
        items: [{ type: 'check', key: 'c-12', at: '2026-12-03T23:59:59Z', id: 12, balance: 12410, source: 'typed' }],
        next: null,
    });

    render(<Activity accountId={3} version={0} isDebt={false} index={2} />);

    expect(await screen.findByText('12,410.00')).toBeVisible();
    expect(screen.queryByText(/^In /)).not.toBeInTheDocument();
});

// This year's, so the rows leave the year out whenever the suite runs
const day = `${new Date().getFullYear()}-12-01`;
const everyday = { id: 3, name: 'Everyday', kind: 'current' as const };
const card = { id: 5, name: 'Travel card', kind: 'credit_card' as const };

const legItem = (id: number, direction: 'in' | 'out', transfer: Record<string, unknown>, balance: number) => ({
    type: 'transaction',
    key: `t-${id}`,
    at: '2026-12-01T10:00:00Z',
    balance_after: balance,
    transaction: {
        id,
        amount: 2900,
        direction,
        created_at: day,
        note: null,
        brand: { id: null, name: 'Transfer', category: null },
        transfer: {
            id: 12,
            label: 'Card payment',
            from: everyday,
            to: card,
            out_transaction_id: 991,
            in_transaction_id: 992,
            amount: 2900,
            received_amount: 2900,
            waiting: false,
            untracked: false,
            ...transfer,
        },
    },
});

it('reads legs from the account’s side, signed by direction, with the balance after', async () => {
    mockedActivity.mockResolvedValue({
        items: [
            legItem(992, 'in', {}, 340),
            legItem(993, 'out', { label: 'Transfer', to: { id: 6, name: 'Rainy day', kind: 'savings' }, out_transaction_id: 993 }, 9100),
        ],
        next: null,
    });

    render(<Activity accountId={5} version={0} isDebt index={2} />);

    expect(await screen.findByText('Payment from Everyday')).toBeVisible();
    expect(screen.getByText('+2,900.00')).toBeVisible();
    expect(screen.getByText('Card payment · 1 Dec')).toBeVisible();
    expect(screen.getByText('To Rainy day')).toBeVisible();
    expect(screen.getByText('Transfer · 1 Dec')).toBeVisible();
    expect(screen.getByText('2,900.00')).toBeVisible();
    expect(screen.getByText('9,100.00')).toBeVisible();
});

it('opens a leg’s transfer, not the usual edit', async () => {
    const onOpenTransaction = jest.fn();
    const onOpenTransfer = jest.fn();
    mockedActivity.mockResolvedValue({ items: [legItem(991, 'out', {}, 9100)], next: null });

    render(<Activity accountId={3} version={0} isDebt={false} index={2} onOpenTransaction={onOpenTransaction} onOpenTransfer={onOpenTransfer} />);

    fireEvent.click(await screen.findByRole('button', { name: /To Travel card/ }));

    expect(onOpenTransfer).toHaveBeenCalledWith(expect.objectContaining({ id: 991 }));
    expect(onOpenTransaction).not.toHaveBeenCalled();
});

it('asks where a waiting leg went', async () => {
    mockedActivity.mockResolvedValue({
        items: [legItem(991, 'out', { id: null, label: 'Transfer', to: null, in_transaction_id: null, waiting: true }, 9100)],
        next: null,
    });

    render(<Activity accountId={3} version={0} isDebt={false} index={2} onOpenTransfer={jest.fn()} />);

    expect(await screen.findByText('Where did it go?')).toHaveClass('text-info');
    expect(screen.getByRole('button', { name: /Transfer/ })).toHaveTextContent('1 Dec');
});

const year = new Date().getFullYear();

const check = (id: number, overrides: Record<string, unknown> = {}) => ({
    type: 'check',
    key: `c-${id}`,
    at: `${year}-12-03T10:00:00Z`,
    id,
    balance: 12410,
    source: 'sms',
    state: 'matches',
    difference: 0,
    ...overrides,
});

const offCheck = (overrides: Record<string, unknown> = {}) => check(12, { state: 'off', difference: -23.4, ...overrides });

// A promise the test settles when it wants to look at the saving state
const deferred = () => {
    let resolve: (value: unknown) => void = () => {};
    const promise = new Promise((done) => {
        resolve = done;
    });

    return { promise, resolve };
};

it('says what each check found: matches, off by in warning text, marked right, or nothing to compare', async () => {
    mockedActivity.mockResolvedValue({
        items: [
            check(14),
            offCheck(),
            check(11, { source: 'typed', state: 'accepted', difference: 40 }),
            check(10, { source: 'typed', state: null, difference: null, at: `${year}-12-01T23:59:59Z` }),
        ],
        next: null,
    });

    render(<Activity accountId={3} version={0} isDebt={false} index={2} />);

    expect(await screen.findByText('Matches')).toBeVisible();
    expect(screen.getByText('Off by 23.40')).toHaveClass('text-warning');
    expect(screen.getByText('Marked right')).not.toHaveClass('text-warning');
    expect(screen.getByText('Matches').parentElement).toHaveTextContent('3 Dec · From an SMS · Matches');
    // The first check has nothing before it to compare
    expect(screen.getByText('1 Dec')).toBeVisible();
    // Without a way to save, an off check offers nothing
    expect(screen.queryByRole('button', { name: 'Add the difference' })).not.toBeInTheDocument();
});

it('adds the difference of a check that’s off, then refreshes the page', async () => {
    const onCheckSettled = jest.fn();
    const saving = deferred();
    mockedActivity.mockResolvedValue({ items: [check(14), offCheck()], next: null });
    mockedDifference.mockReturnValue(saving.promise);

    render(<Activity accountId={3} version={0} isDebt={false} index={2} onCheckSettled={onCheckSettled} />);

    // Only the check that's off offers it
    expect(await screen.findAllByRole('button', { name: 'Add the difference' })).toHaveLength(1);
    fireEvent.click(screen.getByRole('button', { name: 'Add the difference' }));

    // Posts the row's own figure, not one recomputed from fresh data
    expect(mockedDifference).toHaveBeenCalledWith(12, -23.4);
    expect(screen.getByRole('button', { name: 'Adding…' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'It’s right' })).toBeDisabled();

    saving.resolve({ transaction: { id: 77 }, account: { id: 3 } });

    expect(await screen.findByText('Difference added')).toBeVisible();
    expect(onCheckSettled).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole('button', { name: 'It’s right' })).not.toBeInTheDocument();
});

it('marks a check right, and shows what the server says once the page reloads', async () => {
    const onCheckSettled = jest.fn();
    mockedActivity.mockResolvedValue({ items: [offCheck({ source: 'typed' })], next: null });
    mockedAccept.mockResolvedValue({ account: { id: 3 } });

    const { rerender } = render(
        <Activity accountId={3} version={0} isDebt={false} index={2} onCheckRemoved={jest.fn()} onCheckSettled={onCheckSettled} />,
    );

    // A typed check that's off can still be removed
    expect(await screen.findByRole('button', { name: /Remove the balance of 12,410.00/ })).toBeVisible();
    fireEvent.click(screen.getByRole('button', { name: 'It’s right' }));

    await waitFor(() => expect(onCheckSettled).toHaveBeenCalled());
    expect(mockedAccept).toHaveBeenCalledWith(12);
    expect(mockedDifference).not.toHaveBeenCalled();

    mockedActivity.mockResolvedValue({ items: [offCheck({ source: 'typed', state: 'accepted' })], next: null });
    rerender(<Activity accountId={3} version={1} isDebt={false} index={2} onCheckRemoved={jest.fn()} onCheckSettled={onCheckSettled} />);

    // "Marked right" now comes from the server's state, in the row's line, not as a finished action
    await waitFor(() => expect(screen.getByText('Marked right')).not.toHaveClass('text-success'));
    expect(screen.queryByRole('button', { name: 'Add the difference' })).not.toBeInTheDocument();
});

it('says when it couldn’t, with the server’s reason when it gives one, and keeps both actions', async () => {
    const onCheckSettled = jest.fn();
    mockedActivity.mockResolvedValue({ items: [offCheck()], next: null });
    mockedDifference.mockRejectedValue(new AccountRequestError('Invalid', 422, { difference: ['The balances changed since. Look again.'] }));
    mockedAccept.mockRejectedValue(new AccountRequestError('Server Error', 500));

    render(<Activity accountId={3} version={0} isDebt={false} index={2} onCheckSettled={onCheckSettled} />);

    fireEvent.click(await screen.findByRole('button', { name: 'Add the difference' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('The balances changed since. Look again.');
    expect(mockedDifference).toHaveBeenCalledWith(12, -23.4);

    fireEvent.click(await screen.findByRole('button', { name: 'It’s right' }));
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Couldn’t save that. Try again.'));

    expect(onCheckSettled).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Add the difference' })).toBeEnabled();
    expect(screen.getByRole('button', { name: 'It’s right' })).toBeEnabled();
});

it('brings the check Review points at into view, loading older pages until it’s there', async () => {
    const scrollIntoView = jest.fn();
    Element.prototype.scrollIntoView = scrollIntoView as unknown as typeof Element.prototype.scrollIntoView;
    mockedActivity.mockResolvedValueOnce({ items: [check(14, { at: `${year}-12-20T10:00:00Z` })], next: 'older' });
    mockedActivity.mockResolvedValueOnce({ items: [offCheck({ id: 40, key: 'c-40' })], next: 'oldest' });

    render(<Activity accountId={3} version={0} isDebt={false} index={2} focus={{ checkId: 40, nonce: 1 }} />);

    await waitFor(() => expect(scrollIntoView).toHaveBeenCalledTimes(1));
    expect(mockedActivity).toHaveBeenCalledWith(3, 'older');
    // Found: no page past it
    expect(mockedActivity).toHaveBeenCalledTimes(2);

    const row = screen.getByText('Off by 23.40').closest('.rounded-xl');
    expect(row).toHaveClass('bg-secondary');
    expect(row?.parentElement).toHaveFocus();
});

it('finds the day’s check that’s off when Review has no id, and stops past its day', async () => {
    Element.prototype.scrollIntoView = jest.fn() as unknown as typeof Element.prototype.scrollIntoView;
    mockedActivity.mockResolvedValue({
        items: [offCheck({ at: `${year}-12-03T18:00:00Z` }), check(11, { at: `${year}-12-03T09:00:00Z`, state: null })],
        next: 'older',
    });

    const { rerender } = render(<Activity accountId={3} version={0} isDebt={false} index={2} focus={{ day: `${year}-12-03`, nonce: 1 }} />);

    await waitFor(() => expect(screen.getByText('Off by 23.40').closest('.rounded-xl')).toHaveClass('bg-secondary'));
    expect(mockedActivity).toHaveBeenCalledTimes(1);

    // A day that isn't loaded and is newer than the last row: nothing older is fetched for it
    rerender(<Activity accountId={3} version={0} isDebt={false} index={2} focus={{ day: `${year}-12-10`, nonce: 2 }} />);
    await new Promise((done) => setTimeout(done, 0));
    expect(mockedActivity).toHaveBeenCalledTimes(1);
});
