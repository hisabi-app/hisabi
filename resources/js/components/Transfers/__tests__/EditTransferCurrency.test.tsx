import { afterEach, beforeAll, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { updateTransfer } from '@/Api/transfers';
import TransferSheet from '../TransferSheet';
import type { TransferInfo, TransferLeg } from '../types';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

// The real package doesn't parse under jsdom/babel here; Wise is in dollars, Kuwait in dinars
jest.mock('@inertiajs/react', () => ({
    router: { reload: jest.fn() },
    usePage: () => ({
        props: {
            nav: {
                accounts: [
                    {
                        id: 3,
                        name: 'Everyday',
                        kind: 'current',
                        group: 'cash',
                        shown: 12000,
                        is_debt: false,
                        attention: false,
                        currency: 'AED',
                        rate: 1,
                    },
                    {
                        id: 6,
                        name: 'Rainy day',
                        kind: 'savings',
                        group: 'cash',
                        shown: 30000,
                        is_debt: false,
                        attention: false,
                        currency: 'AED',
                        rate: 1,
                    },
                    {
                        id: 12,
                        name: 'Wise',
                        kind: 'current',
                        group: 'cash',
                        shown: 18400,
                        is_debt: false,
                        attention: false,
                        currency: 'USD',
                        rate: 3.6725,
                    },
                    {
                        id: 14,
                        name: 'Kuwait',
                        kind: 'current',
                        group: 'cash',
                        shown: 1250,
                        is_debt: false,
                        attention: false,
                        currency: 'KWD',
                        rate: 11.95,
                    },
                ],
            },
        },
    }),
}));

jest.mock('@/Api/transfers', () => {
    const actual = jest.requireActual<typeof import('@/Api/transfers')>('@/Api/transfers');

    return { ...actual, updateTransfer: jest.fn() };
});

const mockedUpdate = updateTransfer as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

beforeAll(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    // Radix's select scrolls its first option into view, which jsdom can't
    Element.prototype.scrollIntoView = jest.fn() as unknown as typeof Element.prototype.scrollIntoView;
});

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
});

const day = `${new Date().getFullYear()}-12-01`;
const everyday = { id: 3, name: 'Everyday', kind: 'current' as const };
const wise = { id: 12, name: 'Wise', kind: 'current' as const };

const leg = (transfer: Partial<TransferInfo>): TransferLeg => ({
    id: 991,
    amount: 500,
    note: null,
    created_at: day,
    direction: 'out',
    account: wise,
    transfer: {
        id: 12,
        label: 'Transfer',
        from: wise,
        to: everyday,
        out_transaction_id: 991,
        in_transaction_id: 992,
        amount: 500,
        received_amount: 1830,
        waiting: false,
        untracked: false,
        ...transfer,
    },
});

const pick = (label: string, name: string) => {
    fireEvent.keyDown(screen.getByLabelText(label), { key: 'Enter' });
    fireEvent.click(screen.getByRole('option', { name }));
};

it('keeps what a saved transfer between two currencies received, and sends it', async () => {
    mockedUpdate.mockResolvedValue({ transactions: [] });
    render(<TransferSheet leg={leg({})} onClose={jest.fn()} onChanged={jest.fn()} />);

    expect(screen.getByLabelText('Amount (USD)')).toHaveValue(500);
    // What the bank said arrived, not today's rate
    expect(screen.getByLabelText('Received (AED)')).toHaveValue(1830);
    expect(screen.queryByText('At today’s rate. Change it to what arrived.')).not.toBeInTheDocument();

    fireEvent.change(screen.getByLabelText('Amount (USD)'), { target: { value: '510' } });
    expect(screen.getByLabelText('Received (AED)')).toHaveValue(1830);
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalled());
    expect(mockedUpdate.mock.calls[0][1]).toEqual(
        expect.objectContaining({ from_account_id: 12, to_account_id: 3, amount: 510, received_amount: 1830 }),
    );
});

it('asks what arrived once a transfer moves between two currencies, starting at today’s rate', async () => {
    mockedUpdate.mockResolvedValue({ transactions: [] });
    render(
        <TransferSheet
            leg={leg({ from: everyday, to: { id: 6, name: 'Rainy day', kind: 'savings' }, amount: 1000, received_amount: 1000 })}
            onClose={jest.fn()}
            onChanged={jest.fn()}
        />,
    );

    expect(screen.queryByLabelText(/Received/)).not.toBeInTheDocument();

    pick('To', 'Wise');
    // 1,000 AED in dollars
    expect(screen.getByLabelText('Received (USD)')).toHaveValue(272.29);
    expect(screen.getByText('At today’s rate. Change it to what arrived.')).toBeVisible();

    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalled());
    expect(mockedUpdate.mock.calls[0][1]).toEqual(expect.objectContaining({ to_account_id: 12, amount: 1000, received_amount: 272.29 }));
});

it('sends no received amount once both sides are in one currency again', async () => {
    mockedUpdate.mockResolvedValue({ transactions: [] });
    render(<TransferSheet leg={leg({})} onClose={jest.fn()} onChanged={jest.fn()} />);

    pick('From', 'Rainy day');
    expect(screen.queryByLabelText(/Received/)).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalled());
    expect(mockedUpdate.mock.calls[0][1]).not.toHaveProperty('received_amount');
});
