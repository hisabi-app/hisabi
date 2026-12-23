import { afterEach, beforeAll, beforeEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { createTransaction } from '@/Api';
import { createTransfer, TransferRequestError } from '@/Api/transfers';
import type { Navigation } from '@/components/Shell/navigation';
import CreateTransaction from '../CreateTransaction';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

let mockNav: Partial<Navigation> = {};

// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { nav: mockNav } }),
}));

jest.mock('@/Api', () => ({ createTransaction: jest.fn() }));
jest.mock('@/Api/transfers', () => {
    const actual = jest.requireActual<typeof import('@/Api/transfers')>('@/Api/transfers');

    return { ...actual, createTransfer: jest.fn() };
});

// The brand picker as plain buttons, in the order it lists them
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

const mockedCreate = createTransaction as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedTransfer = createTransfer as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

// Radix's select scrolls its first option into view, which jsdom can't
beforeAll(() => {
    Element.prototype.scrollIntoView = jest.fn() as unknown as typeof Element.prototype.scrollIntoView;
});

const brands = [
    { id: 10, name: 'Carrefour', category: { id: 1, name: 'Groceries', type: 'EXPENSES' } },
    { id: 11, name: 'Employer', category: { id: 2, name: 'Salary', type: 'INCOME' } },
];

const accounts: Navigation['accounts'] = [
    { id: 3, name: 'Everyday', kind: 'current', group: 'cash', shown: 1200, is_debt: false, attention: false },
    { id: 7, name: 'Travel card', kind: 'credit_card', group: 'cards', shown: 300, is_debt: true, attention: false },
];

beforeEach(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    mockNav = { accounts, last_account_id: 7 };
});

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
    jest.useRealTimers();
});

const open = () => render(<CreateTransaction brands={brands} showCreate onClose={jest.fn()} onCreate={jest.fn()} />);

const brandOrder = () => Array.from(screen.getByTestId('brands').querySelectorAll('button')).map((button) => button.textContent);

it('starts on Expense, with spending brands first', () => {
    open();

    expect(screen.getByRole('radio', { name: 'Expense' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByRole('radio', { name: 'Income' })).toHaveAttribute('aria-checked', 'false');
    expect(brandOrder()).toEqual(['Carrefour', 'Employer']);
});

it('lists income brands first on Income, and sends the money in', async () => {
    mockedCreate.mockResolvedValue({ data: { transaction: { id: 1 } } });
    open();

    fireEvent.click(screen.getByRole('radio', { name: 'Income' }));
    expect(screen.getByRole('radio', { name: 'Income' })).toHaveAttribute('aria-checked', 'true');
    expect(brandOrder()).toEqual(['Employer', 'Carrefour']);

    // A refund from a shop: picked by hand, Income stays
    fireEvent.click(screen.getByRole('button', { name: 'Carrefour' }));
    fireEvent.change(screen.getByLabelText('Amount (AED)'), { target: { value: '120' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add' }));

    await waitFor(() => expect(mockedCreate).toHaveBeenCalled());
    expect(mockedCreate.mock.calls[0][0]).toEqual(expect.objectContaining({ amount: 120, brandId: 10, direction: 'in', accountId: 7 }));
});

it('follows an income brand until Expense or Income is picked by hand', () => {
    open();

    fireEvent.click(screen.getByRole('button', { name: 'Employer' }));

    expect(screen.getByRole('radio', { name: 'Income' })).toHaveAttribute('aria-checked', 'true');
});

it('starts on the account last used', () => {
    open();

    expect(screen.getByLabelText('Account')).toHaveTextContent('Travel card');
    expect(screen.getByLabelText('Account')).not.toHaveTextContent('Everyday');
});

it('starts on No account when the last one is closed', () => {
    mockNav = { accounts, last_account_id: 9 };
    open();

    expect(screen.getByLabelText('Account')).toHaveTextContent('No account');
});

it('sends a time for today, so a balance checked earlier the same day still counts it (B6)', async () => {
    jest.useFakeTimers().setSystemTime(new Date(2026, 11, 20, 10, 0, 0));
    mockedCreate.mockResolvedValue({ data: { transaction: { id: 1 } } });
    open();

    fireEvent.click(screen.getByRole('button', { name: 'Carrefour' }));
    fireEvent.change(screen.getByLabelText('Amount (AED)'), { target: { value: '45' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add' }));
    jest.useRealTimers();

    await waitFor(() => expect(mockedCreate).toHaveBeenCalled());
    expect(mockedCreate.mock.calls[0][0]).toEqual(expect.objectContaining({ createdAt: '2026-12-20 10:00:00' }));
});

it('leaves a past day date-only, with no time (B6)', async () => {
    jest.useFakeTimers().setSystemTime(new Date(2026, 11, 20, 10, 0, 0));
    mockedCreate.mockResolvedValue({ data: { transaction: { id: 1 } } });
    open();

    fireEvent.change(screen.getByLabelText('Date'), { target: { value: '2026-12-01' } });
    fireEvent.click(screen.getByRole('button', { name: 'Carrefour' }));
    fireEvent.change(screen.getByLabelText('Amount (AED)'), { target: { value: '45' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add' }));
    jest.useRealTimers();

    await waitFor(() => expect(mockedCreate).toHaveBeenCalled());
    expect(mockedCreate.mock.calls[0][0]).toEqual(expect.objectContaining({ createdAt: '2026-12-01' }));
});

it('leaves the account out entirely without accounts', async () => {
    mockNav = { accounts: [], last_account_id: null };
    mockedCreate.mockResolvedValue({ data: { transaction: { id: 1 } } });
    open();

    expect(screen.queryByLabelText('Account')).not.toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Carrefour' }));
    fireEvent.change(screen.getByLabelText('Amount (AED)'), { target: { value: '45.5' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add' }));

    await waitFor(() => expect(mockedCreate).toHaveBeenCalled());
    expect(mockedCreate.mock.calls[0][0]).toEqual(expect.objectContaining({ amount: 45.5, direction: 'out', accountId: undefined }));
});

it('starts on the page’s own account when asked from it', () => {
    render(<CreateTransaction brands={brands} showCreate start={{ accountId: 3 }} onClose={jest.fn()} onCreate={jest.fn()} />);

    expect(screen.getByRole('radio', { name: 'Expense' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByLabelText('Account')).toHaveTextContent('Everyday');
});

const pick = (label: string, name: string) => {
    fireEvent.keyDown(screen.getByLabelText(label), { key: 'Enter' });
    fireEvent.click(screen.getByRole('option', { name }));
};

it('offers Transfer only once there are two open accounts', () => {
    open();
    expect(screen.getByRole('radio', { name: 'Transfer' })).toBeVisible();
    cleanup();

    mockNav = { accounts: accounts.slice(0, 1), last_account_id: 3 };
    open();
    expect(screen.queryByRole('radio', { name: 'Transfer' })).not.toBeInTheDocument();
});

it('swaps the brand and account for From and To, starting From on the account last used', () => {
    open();

    fireEvent.click(screen.getByRole('radio', { name: 'Transfer' }));

    expect(screen.getByRole('radio', { name: 'Transfer' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.queryByTestId('brands')).not.toBeInTheDocument();
    expect(screen.queryByLabelText('Account')).not.toBeInTheDocument();
    expect(screen.getByLabelText('From')).toHaveTextContent('Travel card');
    // "Received" only when the money changes currency
    expect(screen.queryByLabelText(/Received/)).not.toBeInTheDocument();
});

it('never offers From’s account as To, nor No account', () => {
    open();
    fireEvent.click(screen.getByRole('radio', { name: 'Transfer' }));

    fireEvent.keyDown(screen.getByLabelText('To'), { key: 'Enter' });

    expect(screen.getAllByRole('option').map((option) => option.textContent)).toEqual(['Everyday']);
});

it('waits for both accounts and an amount', () => {
    open();
    fireEvent.click(screen.getByRole('radio', { name: 'Transfer' }));
    fireEvent.change(screen.getByLabelText('Amount (AED)'), { target: { value: '500' } });

    expect(screen.getByRole('button', { name: 'Add' })).toBeDisabled();

    pick('To', 'Everyday');
    expect(screen.getByRole('button', { name: 'Add' })).toBeEnabled();

    fireEvent.change(screen.getByLabelText('Amount (AED)'), { target: { value: '0' } });
    expect(screen.getByRole('button', { name: 'Add' })).toBeDisabled();
});

it('clears To when From becomes the same account', () => {
    open();
    fireEvent.click(screen.getByRole('radio', { name: 'Transfer' }));
    pick('To', 'Everyday');
    pick('From', 'Everyday');

    expect(screen.getByLabelText('From')).toHaveTextContent('Everyday');
    expect(screen.getByLabelText('To')).toHaveTextContent('Choose an account');
});

it('adds the transfer, today at this moment (B6)', async () => {
    jest.useFakeTimers().setSystemTime(new Date(2026, 11, 20, 10, 0, 0));
    const onCreate = jest.fn();
    mockedTransfer.mockResolvedValue({ transactions: [{ id: 991 }, { id: 992 }] });
    render(<CreateTransaction brands={brands} showCreate onClose={jest.fn()} onCreate={onCreate} />);

    fireEvent.click(screen.getByRole('radio', { name: 'Transfer' }));
    pick('To', 'Everyday');
    fireEvent.change(screen.getByLabelText('Amount (AED)'), { target: { value: '2900' } });
    fireEvent.change(screen.getByLabelText('Note (optional)'), { target: { value: 'December bill' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add' }));
    jest.useRealTimers();

    await waitFor(() => expect(onCreate).toHaveBeenCalledWith({ id: 991 }));
    expect(mockedTransfer).toHaveBeenCalledWith({
        from_account_id: 7,
        to_account_id: 3,
        amount: 2900,
        created_at: '2026-12-20',
        time: '10:00:00',
        note: 'December bill',
    });
    expect(mockedCreate).not.toHaveBeenCalled();
});

it('says why the server refused a transfer', async () => {
    mockedTransfer.mockRejectedValue(new TransferRequestError('Invalid', 422, { to_account_id: ['Travel card is closed.'] }));
    open();

    fireEvent.click(screen.getByRole('radio', { name: 'Transfer' }));
    pick('To', 'Everyday');
    fireEvent.change(screen.getByLabelText('Amount (AED)'), { target: { value: '100' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add' }));

    expect(await screen.findByText('Travel card is closed.')).toBeVisible();
});

const wise = {
    id: 12,
    name: 'Wise',
    kind: 'current' as const,
    group: 'cash' as const,
    shown: 18400,
    is_debt: false,
    attention: false,
    currency: 'USD',
    rate: 3.6725,
};
const kuwait = {
    id: 14,
    name: 'Kuwait',
    kind: 'current' as const,
    group: 'cash' as const,
    shown: 1250,
    is_debt: false,
    attention: false,
    currency: 'KWD',
    rate: null,
};
const inAed = accounts.map((account) => ({ ...account, currency: 'AED', rate: 1 }));

it('labels an expense’s amount in its account’s currency', () => {
    mockNav = { accounts: [...inAed, wise], last_account_id: 12 };
    open();

    expect(screen.getByLabelText('Amount (USD)')).toBeInTheDocument();

    pick('Account', 'Everyday');
    expect(screen.getByLabelText('Amount (AED)')).toBeInTheDocument();
});

it('asks what arrived when the money changes currency, at today’s rate until it’s typed', async () => {
    mockNav = { accounts: [...inAed, wise], last_account_id: 12 };
    mockedTransfer.mockResolvedValue({ transactions: [{ id: 991 }, { id: 992 }] });
    open();

    fireEvent.click(screen.getByRole('radio', { name: 'Transfer' }));
    expect(screen.getByLabelText('From')).toHaveTextContent('Wise');
    pick('To', 'Everyday');
    fireEvent.change(screen.getByLabelText('Amount (USD)'), { target: { value: '500' } });

    expect(screen.getByLabelText('Received (AED)')).toHaveValue(1836.25);
    expect(screen.getByText('At today’s rate. Change it to what arrived.')).toBeVisible();

    // It follows the amount until it's typed, then keeps what was typed
    fireEvent.change(screen.getByLabelText('Amount (USD)'), { target: { value: '1000' } });
    expect(screen.getByLabelText('Received (AED)')).toHaveValue(3672.5);
    fireEvent.change(screen.getByLabelText('Received (AED)'), { target: { value: '3660' } });
    fireEvent.change(screen.getByLabelText('Amount (USD)'), { target: { value: '1001' } });
    expect(screen.getByLabelText('Received (AED)')).toHaveValue(3660);
    expect(screen.queryByText('At today’s rate. Change it to what arrived.')).not.toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Add' }));

    await waitFor(() => expect(mockedTransfer).toHaveBeenCalled());
    expect(mockedTransfer.mock.calls[0][0]).toEqual(
        expect.objectContaining({ from_account_id: 12, to_account_id: 3, amount: 1001, received_amount: 3660 }),
    );
});

it('starts over at the rate when To moves to another currency', () => {
    mockNav = { accounts: [...inAed, wise, { ...kuwait, rate: 11.95 }], last_account_id: 12 };
    open();

    fireEvent.click(screen.getByRole('radio', { name: 'Transfer' }));
    pick('To', 'Everyday');
    fireEvent.change(screen.getByLabelText('Amount (USD)'), { target: { value: '100' } });
    fireEvent.change(screen.getByLabelText('Received (AED)'), { target: { value: '360' } });

    pick('To', 'Kuwait');
    // 100 × 3.6725 ÷ 11.95
    expect(screen.getByLabelText('Received (KWD)')).toHaveValue(30.73);

    // Back between the same two currencies as what was typed: it's still there
    pick('To', 'Travel card');
    expect(screen.getByLabelText('Received (AED)')).toHaveValue(360);
});

it('leaves Received to be typed when a side has no rate, and waits for it', () => {
    mockNav = { accounts: [...inAed, kuwait], last_account_id: 14 };
    open();

    fireEvent.click(screen.getByRole('radio', { name: 'Transfer' }));
    pick('To', 'Everyday');
    fireEvent.change(screen.getByLabelText('Amount (KWD)'), { target: { value: '100' } });

    expect(screen.getByLabelText('Received (AED)')).toHaveValue(null);
    expect(screen.queryByText('At today’s rate. Change it to what arrived.')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Add' })).toBeDisabled();

    fireEvent.change(screen.getByLabelText('Received (AED)'), { target: { value: '1195' } });
    expect(screen.getByRole('button', { name: 'Add' })).toBeEnabled();
});

it('starts as a transfer from the page’s account when asked', () => {
    render(<CreateTransaction brands={brands} showCreate start={{ mode: 'transfer', accountId: 3 }} onClose={jest.fn()} onCreate={jest.fn()} />);

    expect(screen.getByRole('radio', { name: 'Transfer' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByLabelText('From')).toHaveTextContent('Everyday');
    expect(screen.getByLabelText('To')).toHaveTextContent('Choose an account');
});

it('starts a transfer into a card from its page, so paying it is the default', () => {
    mockNav = { accounts, last_account_id: 3 };
    render(<CreateTransaction brands={brands} showCreate start={{ mode: 'transfer', accountId: 7 }} onClose={jest.fn()} onCreate={jest.fn()} />);

    expect(screen.getByLabelText('From')).toHaveTextContent('Everyday');
    expect(screen.getByLabelText('To')).toHaveTextContent('Travel card');
});

it('turns a draft closed by accident into a transfer when that’s what was asked, keeping what was typed', () => {
    const { rerender } = render(<CreateTransaction brands={brands} showCreate onClose={jest.fn()} onCreate={jest.fn()} />);
    fireEvent.change(screen.getByLabelText('Amount (AED)'), { target: { value: '80' } });

    rerender(<CreateTransaction brands={brands} showCreate={false} onClose={jest.fn()} onCreate={jest.fn()} />);
    rerender(<CreateTransaction brands={brands} showCreate start={{ mode: 'transfer' }} onClose={jest.fn()} onCreate={jest.fn()} />);

    expect(screen.getByRole('radio', { name: 'Transfer' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByLabelText('Amount (AED)')).toHaveValue(80);
});
