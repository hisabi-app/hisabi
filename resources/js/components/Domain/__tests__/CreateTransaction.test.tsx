import { afterEach, beforeEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { createTransaction } from '@/Api';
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
