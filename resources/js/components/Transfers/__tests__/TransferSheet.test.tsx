import { afterEach, beforeAll, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { getAllBrands } from '@/Api';
import { deleteTransfer, settleLeg, TransferRequestError, unlinkTransfer, updateTransfer } from '@/Api/transfers';
import TransferSheet from '../TransferSheet';
import type { TransferInfo, TransferLeg } from '../types';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    router: { reload: jest.fn() },
    usePage: () => ({
        props: {
            nav: {
                accounts: [
                    { id: 3, name: 'Everyday', kind: 'current', group: 'cash', shown: 12000, is_debt: false, attention: false },
                    { id: 5, name: 'Travel card', kind: 'credit_card', group: 'cards', shown: 2900, is_debt: true, attention: false },
                    { id: 6, name: 'Rainy day', kind: 'savings', group: 'cash', shown: 30000, is_debt: false, attention: false },
                ],
            },
        },
    }),
}));

jest.mock('@/Api', () => ({ getAllBrands: jest.fn() }));
jest.mock('@/Api/transfers', () => {
    const actual = jest.requireActual<typeof import('@/Api/transfers')>('@/Api/transfers');

    return { ...actual, updateTransfer: jest.fn(), unlinkTransfer: jest.fn(), deleteTransfer: jest.fn(), settleLeg: jest.fn() };
});

// The brand picker as plain buttons
jest.mock('@/components/Global/Combobox', () => ({
    __esModule: true,
    default: ({ items, onChange }: { items: { id: number; name: string }[]; onChange: (item: unknown) => void }) => (
        <div data-testid="brands">
            {items.map((item) => (
                <button key={item.id} type="button" onClick={() => onChange(item)}>
                    {item.name}
                </button>
            ))}
        </div>
    ),
}));

const mockedUpdate = updateTransfer as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedUnlink = unlinkTransfer as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedDelete = deleteTransfer as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedSettle = settleLeg as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedBrands = getAllBrands as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

beforeAll(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    // Radix's select scrolls its first option into view, which jsdom can't
    Element.prototype.scrollIntoView = jest.fn() as unknown as typeof Element.prototype.scrollIntoView;
});

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
    jest.useRealTimers();
});

// This year's, so the sheet leaves the year out whenever the suite runs
const day = `${new Date().getFullYear()}-12-01`;
const everyday = { id: 3, name: 'Everyday', kind: 'current' as const };
const card = { id: 5, name: 'Travel card', kind: 'credit_card' as const };

const info = (overrides: Partial<TransferInfo> = {}): TransferInfo => ({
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
    ...overrides,
});

const leg = (transfer: Partial<TransferInfo> = {}, overrides: Partial<TransferLeg> = {}): TransferLeg => ({
    id: 991,
    amount: 2900,
    note: null,
    created_at: day,
    direction: 'out',
    account: everyday,
    transfer: info(transfer),
    ...overrides,
});

const waiting = leg({ id: null, label: 'Transfer', to: null, in_transaction_id: null, waiting: true, amount: 2000 }, { amount: 2000 });

const open = (value: TransferLeg) => {
    const onChanged = jest.fn();
    const onClose = jest.fn();
    render(<TransferSheet leg={value} onClose={onClose} onChanged={onChanged} />);

    return { onChanged, onClose };
};

it('opens a transfer as one thing: its accounts, amount, day and note', () => {
    open(leg());

    expect(screen.getByRole('heading', { name: 'Card payment' })).toBeVisible();
    expect(screen.getByText('2,900.00 from Everyday to Travel card · 1 Dec')).toBeVisible();
    expect(screen.getByLabelText('From')).toHaveTextContent('Everyday');
    expect(screen.getByLabelText('To')).toHaveTextContent('Travel card');
    expect(screen.getByLabelText('Amount (AED)')).toHaveValue(2900);
    expect(screen.getByLabelText('Date')).toHaveValue(day);
});

it('saves changes on both legs, moving one to another account', async () => {
    mockedUpdate.mockResolvedValue({ transactions: [] });
    const { onChanged, onClose } = open(leg());

    fireEvent.keyDown(screen.getByLabelText('To'), { key: 'Enter' });
    // To never offers From's account, nor "No account"
    expect(screen.getAllByRole('option').map((option) => option.textContent)).toEqual(['Travel card', 'Rainy day']);
    fireEvent.click(screen.getByRole('option', { name: 'Rainy day' }));
    fireEvent.change(screen.getByLabelText('Amount (AED)'), { target: { value: '3000' } });
    fireEvent.change(screen.getByLabelText('Note (optional)'), { target: { value: 'December' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    expect(onClose).toHaveBeenCalled();
    // The day wasn't changed: it keeps its time
    expect(mockedUpdate).toHaveBeenCalledWith(12, { from_account_id: 3, to_account_id: 6, amount: 3000, created_at: day, note: 'December' });
});

it('keeps a side you don’t track as it is', async () => {
    mockedUpdate.mockResolvedValue({ transactions: [] });
    open(leg({ label: 'Transfer', to: null, in_transaction_id: null, untracked: true }));

    expect(screen.getByText('An account you don’t track')).toBeVisible();
    expect(screen.getByText('It stays, as a transaction of its own.')).toBeVisible();

    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalled());
    expect(mockedUpdate.mock.calls[0][1]).toEqual(expect.objectContaining({ from_account_id: 3, to_account_id: null }));
});

// B3: a pasted card payment can leave its paying leg on no account; the leg is there (out_transaction_id is
// set), so From must still be picked, unlike a side the transfer never tracked
it('shows the From picker, required, when its out leg has no account yet (B3)', async () => {
    mockedUpdate.mockResolvedValue({ transactions: [] });
    const { onChanged } = open(leg({ from: null }, { account: null }));

    expect(screen.getByLabelText('From')).toHaveTextContent('Choose an account');
    expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();

    fireEvent.keyDown(screen.getByLabelText('From'), { key: 'Enter' });
    fireEvent.click(screen.getByRole('option', { name: 'Everyday' }));
    expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled();
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    expect(mockedUpdate).toHaveBeenCalledWith(12, expect.objectContaining({ from_account_id: 3, to_account_id: 5 }));
});

it('unlinks, keeping both as two separate transactions', async () => {
    mockedUnlink.mockResolvedValue({ transactions: [] });
    const { onChanged } = open(leg());

    expect(screen.getByText('Both stay, as two separate transactions.')).toBeVisible();
    fireEvent.click(screen.getByRole('button', { name: 'Unlink' }));

    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    expect(mockedUnlink).toHaveBeenCalledWith(12);
});

it('asks before deleting, says both sides go, and starts on Cancel', async () => {
    mockedDelete.mockResolvedValue({ deleted: [991, 992] });
    const { onChanged } = open(leg());

    fireEvent.click(screen.getByRole('button', { name: 'Delete' }));

    expect(await screen.findByRole('heading', { name: 'Delete this transfer?' })).toBeVisible();
    expect(screen.getByText(/Both sides are removed: the money out of Everyday and into Travel card/)).toBeVisible();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Cancel' })).toHaveFocus());
    expect(mockedDelete).not.toHaveBeenCalled();

    fireEvent.click(screen.getByRole('button', { name: 'Delete transfer' }));

    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    expect(mockedDelete).toHaveBeenCalledWith(12);
});

it('asks where a waiting leg went, offering every other open account', () => {
    open(waiting);

    expect(screen.getByRole('heading', { name: 'Where did 2,000.00 go?' })).toBeVisible();
    expect(screen.getByText(/Left Everyday on 1 Dec/)).toBeVisible();
    expect(screen.queryByRole('button', { name: /Everyday/ })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Travel card/ })).toBeVisible();
    expect(screen.getByRole('button', { name: /Rainy day/ })).toBeVisible();
    expect(screen.getByRole('button', { name: 'An account I don’t track' })).toBeVisible();
    expect(screen.getByRole('button', { name: 'Not a transfer' })).toBeVisible();
});

it('settles a waiting leg on the account picked', async () => {
    mockedSettle.mockResolvedValue({ transactions: [] });
    const { onChanged } = open(waiting);

    fireEvent.click(screen.getByRole('button', { name: /Rainy day/ }));

    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    expect(mockedSettle).toHaveBeenCalledWith(991, { account_id: 6 });
});

it('closes a waiting leg one-sided, to an account you don’t track', async () => {
    mockedSettle.mockResolvedValue({ transactions: [] });
    const { onChanged } = open(waiting);

    fireEvent.click(screen.getByRole('button', { name: 'An account I don’t track' }));

    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    expect(mockedSettle).toHaveBeenCalledWith(991, { untracked: true });
});

it('makes a waiting leg a brand’s transaction when it isn’t a transfer', async () => {
    mockedSettle.mockResolvedValue({ transactions: [] });
    mockedBrands.mockResolvedValue({
        data: {
            allBrands: [
                { id: 11, name: 'Employer', category: { id: 2, name: 'Salary', type: 'INCOME' } },
                { id: 10, name: 'Carrefour', category: { id: 1, name: 'Groceries', type: 'EXPENSES' } },
            ],
        },
    });
    const { onChanged } = open(waiting);

    fireEvent.click(screen.getByRole('button', { name: 'Not a transfer' }));

    expect(screen.getByRole('heading', { name: 'Which brand was it?' })).toBeVisible();
    expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();
    // Money that went out: spending brands first
    await waitFor(() => expect(screen.getByTestId('brands')).toHaveTextContent('CarrefourEmployer'));

    fireEvent.click(screen.getByRole('button', { name: 'Carrefour' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    expect(mockedSettle).toHaveBeenCalledWith(991, { brand_id: 10 });
});

it('says why a waiting leg couldn’t be settled', async () => {
    mockedSettle.mockRejectedValue(new TransferRequestError('Invalid', 422, { account_id: ['Rainy day is closed.'] }));
    const { onChanged } = open(waiting);

    fireEvent.click(screen.getByRole('button', { name: /Rainy day/ }));

    expect(await screen.findByText('Rainy day is closed.')).toBeVisible();
    expect(onChanged).not.toHaveBeenCalled();
});

it('puts a day changed to today at this moment (B6)', async () => {
    jest.useFakeTimers().setSystemTime(new Date(2026, 11, 20, 10, 0, 0));
    mockedUpdate.mockResolvedValue({ transactions: [] });
    open(leg({}, { created_at: '2026-12-01' }));

    fireEvent.change(screen.getByLabelText('Date'), { target: { value: '2026-12-20' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    jest.useRealTimers();

    await waitFor(() => expect(mockedUpdate).toHaveBeenCalled());
    expect(mockedUpdate.mock.calls[0][1]).toEqual(expect.objectContaining({ created_at: '2026-12-20', time: '10:00:00' }));
});
