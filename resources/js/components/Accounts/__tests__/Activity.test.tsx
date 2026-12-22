import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { deleteBalanceCheck, getAccountActivity } from '@/Api/accounts';
import Activity from '../Activity';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api/accounts', () => ({ getAccountActivity: jest.fn(), deleteBalanceCheck: jest.fn() }));
// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }: { children?: React.ReactNode }) => <a {...props}>{children}</a>,
}));

const mockedActivity = getAccountActivity as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedDelete = deleteBalanceCheck as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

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
