import { afterEach, beforeAll, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { AccountRequestError, createAccount } from '@/Api/accounts';
import { moveBrandToAccount, previewMoveBrandToAccount } from '@/Api/brands';
import type { NavAccount } from '@/components/Shell/navigation';
import MoveBrandSheet, { alreadyOnAccountsLine, canMoveToAccount, goalLines, moveTargets, movePreviewLine } from '../MoveBrandSheet';
import type { MoveBrandPreview } from '../types';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api/brands', () => ({ previewMoveBrandToAccount: jest.fn(), moveBrandToAccount: jest.fn() }));
jest.mock('@/Api/accounts', () => {
    const actual = jest.requireActual<typeof import('@/Api/accounts')>('@/Api/accounts');

    return { ...actual, createAccount: jest.fn(), assignPastTransactions: jest.fn() };
});

const mockedPreview = previewMoveBrandToAccount as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedMove = moveBrandToAccount as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedCreate = createAccount as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

beforeAll(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    // Radix's select scrolls its first option into view, which jsdom can't
    Element.prototype.scrollIntoView = jest.fn() as unknown as typeof Element.prototype.scrollIntoView;
});

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
});

// In the sidebar's order: cash and bank, cards, investments
const accounts: NavAccount[] = [
    { id: 3, name: 'Everyday', kind: 'current', group: 'cash', shown: 12000, is_debt: false, attention: false },
    { id: 6, name: 'Rainy day', kind: 'savings', group: 'cash', shown: 30000, is_debt: false, attention: false },
    { id: 7, name: 'Travel card', kind: 'credit_card', group: 'cards', shown: 2900, is_debt: true, attention: false },
    { id: 8, name: 'Index fund', kind: 'investment', group: 'investments', shown: 18000, is_debt: false, attention: false },
];

const brand = { id: 5, name: 'General Saving', transactionsCount: 97, category: { type: 'SAVINGS' } };

const preview = (overrides: Partial<MoveBrandPreview> = {}): MoveBrandPreview => ({
    count: 97,
    into: { count: 90, total: 7480.03 },
    out_of: { count: 7, total: 1200 },
    earliest: '2021-03-01',
    latest: '2026-12-01',
    already_on_accounts: 12,
    goals: [],
    ...overrides,
});

const pickAccount = (label: string, name: string) => {
    fireEvent.keyDown(screen.getByLabelText(label), { key: 'Enter' });
    fireEvent.click(screen.getByRole('option', { name }));
};

it('offers the move for a Savings or Investment brand with transactions', () => {
    expect(canMoveToAccount(brand)).toBe(true);
    expect(canMoveToAccount({ ...brand, category: { type: 'INVESTMENT' } })).toBe(true);
    expect(canMoveToAccount({ ...brand, category: { type: 'EXPENSES' } })).toBe(false);
    expect(canMoveToAccount({ ...brand, category: null })).toBe(false);
    expect(canMoveToAccount({ ...brand, transactionsCount: 0 })).toBe(false);
});

it('puts savings and investment accounts first, the brand’s own kind first of the two', () => {
    expect(moveTargets(accounts, 'SAVINGS').map((account) => account.name)).toEqual(['Rainy day', 'Index fund', 'Everyday', 'Travel card']);
    expect(moveTargets(accounts, 'INVESTMENT').map((account) => account.name)).toEqual(['Index fund', 'Rainy day', 'Everyday', 'Travel card']);
});

it('says what moves, in and out, in a line', () => {
    expect(movePreviewLine(preview())).toBe('Moves 97 transactions: 7,480.03 in, 1,200.00 out.');
    expect(movePreviewLine(preview({ count: 1, into: { count: 1, total: 500 }, out_of: { count: 0, total: 0 } }))).toBe(
        'Moves 1 transaction: 500.00 in.',
    );
    expect(movePreviewLine(preview({ count: 2, into: { count: 0, total: 0 }, out_of: { count: 2, total: 300.5 } }))).toBe(
        'Moves 2 transactions: 300.50 out.',
    );
    expect(movePreviewLine(preview({ count: 0, into: { count: 0, total: 0 }, out_of: { count: 0, total: 0 } }))).toBe('There’s nothing to move.');

    expect(alreadyOnAccountsLine(12)).toBe('12 are on other accounts, which become the other side.');
    expect(alreadyOnAccountsLine(1)).toBe('1 is on another account, which becomes the other side.');
    expect(alreadyOnAccountsLine(0)).toBeNull();
});

it('says what a goal over the brand’s category becomes', () => {
    expect(
        goalLines(
            [
                { id: 1, name: 'Rainy fund', becomes: 'account' },
                { id: 2, name: 'Car fund', becomes: 'less' },
            ],
            'Rainy day',
        ),
    ).toEqual(['Rainy fund will track Rainy day.', 'Car fund will count less.']);
    expect(goalLines([], 'Rainy day')).toEqual([]);
});

it('lists the accounts to move onto, savings first, and a new one', () => {
    render(<MoveBrandSheet brand={brand} accounts={accounts} onClose={jest.fn()} onMoved={jest.fn()} />);

    expect(screen.getByText('Move General Saving to an account')).toBeVisible();
    expect(screen.getByText('Its 97 transactions become transfers on an account. Which one?')).toBeVisible();
    const names = screen.getAllByRole('button').map((button) => button.textContent);
    expect(names.indexOf('Rainy day')).toBeLessThan(names.indexOf('Index fund'));
    expect(names.indexOf('Index fund')).toBeLessThan(names.indexOf('Everyday'));
    expect(screen.getByRole('button', { name: 'New account' })).toBeVisible();
    expect(mockedPreview).not.toHaveBeenCalled();
});

it('previews the move to an account untracked by default, and moves them', async () => {
    const onMoved = jest.fn();
    mockedPreview.mockResolvedValue(preview());
    mockedMove.mockResolvedValue({ moved: 97, account: accounts[1] });
    render(<MoveBrandSheet brand={brand} accounts={accounts} onClose={jest.fn()} onMoved={onMoved} />);

    fireEvent.click(screen.getByRole('button', { name: 'Rainy day' }));

    expect(screen.getByRole('radio', { name: 'An account I don’t track' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByText('Recommended for history')).toBeVisible();
    await waitFor(() => expect(screen.getByText('Moves 97 transactions: 7,480.03 in, 1,200.00 out.')).toBeVisible());
    expect(screen.getByText('12 are on other accounts, which become the other side.')).toBeVisible();
    expect(mockedPreview).toHaveBeenCalledWith(5, 6, 'untracked');

    fireEvent.click(screen.getByRole('button', { name: 'Move 97 transactions' }));

    await waitFor(() => expect(onMoved).toHaveBeenCalledWith({ moved: 97, account: accounts[1] }));
    expect(mockedMove).toHaveBeenCalledWith(5, 6, 'untracked');
});

it('shows a muted line under the preview for each goal over the brand’s category', async () => {
    mockedPreview.mockResolvedValue(
        preview({
            goals: [
                { id: 1, name: 'Rainy fund', becomes: 'account' },
                { id: 2, name: 'Car fund', becomes: 'less' },
            ],
        }),
    );
    mockedMove.mockResolvedValue({ moved: 97, account: accounts[1] });
    render(<MoveBrandSheet brand={brand} accounts={accounts} onClose={jest.fn()} onMoved={jest.fn()} />);

    fireEvent.click(screen.getByRole('button', { name: 'Rainy day' }));

    await waitFor(() => expect(screen.getByText('Rainy fund will track Rainy day.')).toBeVisible());
    expect(screen.getByText('Car fund will count less.')).toBeVisible();
});

it('leaves them waiting to find later', async () => {
    mockedPreview.mockResolvedValue(preview({ already_on_accounts: 0 }));
    mockedMove.mockResolvedValue({ moved: 97, account: accounts[1] });
    render(<MoveBrandSheet brand={brand} accounts={accounts} onClose={jest.fn()} onMoved={jest.fn()} />);

    fireEvent.click(screen.getByRole('button', { name: 'Rainy day' }));
    fireEvent.click(screen.getByRole('radio', { name: 'Find it later' }));

    await waitFor(() => expect(mockedPreview).toHaveBeenCalledWith(5, 6, 'waiting'));
    expect(screen.getByText('Each one waits in Needs you')).toBeVisible();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Move 97 transactions' })).toBeEnabled());
    expect(screen.queryByText(/on other accounts/)).not.toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Move 97 transactions' }));
    await waitFor(() => expect(mockedMove).toHaveBeenCalledWith(5, 6, 'waiting'));
});

it('waits for the account the money came from, then sends its id', async () => {
    mockedPreview.mockResolvedValue(preview());
    mockedMove.mockResolvedValue({ moved: 97, account: accounts[1] });
    render(<MoveBrandSheet brand={brand} accounts={accounts} onClose={jest.fn()} onMoved={jest.fn()} />);

    fireEvent.click(screen.getByRole('button', { name: 'Rainy day' }));
    await waitFor(() => expect(mockedPreview).toHaveBeenCalledTimes(1));
    fireEvent.click(screen.getByRole('radio', { name: 'From an account' }));

    expect(screen.getByRole('button', { name: 'Move 97 transactions' })).toBeDisabled();

    // The account moved onto isn't a choice for its other side
    fireEvent.keyDown(screen.getByLabelText('Which account'), { key: 'Enter' });
    expect(screen.queryByRole('option', { name: 'Rainy day' })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('option', { name: 'Everyday' }));

    await waitFor(() => expect(mockedPreview).toHaveBeenLastCalledWith(5, 6, 3));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Move 97 transactions' })).toBeEnabled());

    fireEvent.click(screen.getByRole('button', { name: 'Move 97 transactions' }));
    await waitFor(() => expect(mockedMove).toHaveBeenCalledWith(5, 6, 3));
});

it('says why the move was refused, and keeps the sheet open', async () => {
    const onMoved = jest.fn();
    mockedPreview.mockResolvedValue(preview());
    mockedMove.mockRejectedValue(new AccountRequestError('Invalid', 422, { brand: ['Only a Savings or Investment brand can move to an account.'] }));
    render(<MoveBrandSheet brand={brand} accounts={accounts} onClose={jest.fn()} onMoved={onMoved} />);

    fireEvent.click(screen.getByRole('button', { name: 'Rainy day' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Move 97 transactions' })).toBeEnabled());
    fireEvent.click(screen.getByRole('button', { name: 'Move 97 transactions' }));

    await waitFor(() => expect(screen.getByText('Only a Savings or Investment brand can move to an account.')).toBeVisible());
    expect(onMoved).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Move 97 transactions' })).toBeEnabled();
});

it('says when the preview couldn’t load, and tries again', async () => {
    mockedPreview.mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce(preview());
    render(<MoveBrandSheet brand={brand} accounts={accounts} onClose={jest.fn()} onMoved={jest.fn()} />);

    fireEvent.click(screen.getByRole('button', { name: 'Rainy day' }));
    await waitFor(() => expect(screen.getByText('Couldn’t check what moves.')).toBeVisible());
    expect(screen.getByRole('button', { name: 'Move them' })).toBeDisabled();

    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    await waitFor(() => expect(screen.getByText('Moves 97 transactions: 7,480.03 in, 1,200.00 out.')).toBeVisible());
});

it('goes back to the accounts to pick another', async () => {
    mockedPreview.mockResolvedValue(preview());
    render(<MoveBrandSheet brand={brand} accounts={accounts} onClose={jest.fn()} onMoved={jest.fn()} />);

    fireEvent.click(screen.getByRole('button', { name: 'Rainy day' }));
    await waitFor(() => expect(mockedPreview).toHaveBeenCalledWith(5, 6, 'untracked'));
    fireEvent.click(screen.getByRole('button', { name: 'Change account' }));
    fireEvent.click(screen.getByRole('button', { name: 'Index fund' }));

    await waitFor(() => expect(mockedPreview).toHaveBeenLastCalledWith(5, 8, 'untracked'));
});

it('starts a new savings account, then moves onto it', async () => {
    const onAccountAdded = jest.fn();
    mockedPreview.mockResolvedValue(preview());
    mockedCreate.mockResolvedValue({
        account: { id: 9, name: 'Emergency fund', kind: 'savings', numbers: [] },
        past: { count: 0, elsewhere: 0 },
    });
    render(<MoveBrandSheet brand={brand} accounts={accounts} onClose={jest.fn()} onMoved={jest.fn()} onAccountAdded={onAccountAdded} />);

    fireEvent.click(screen.getByRole('button', { name: 'New account' }));

    // Straight to its fields, as a savings account (still changeable)
    await waitFor(() => expect(screen.getByLabelText('Name')).toBeVisible());
    expect(screen.getByPlaceholderText('e.g. Rainy day')).toBeVisible();
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Emergency fund' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add account' }));

    await waitFor(() => expect(onAccountAdded).toHaveBeenCalled());
    expect(mockedCreate).toHaveBeenCalledWith(expect.objectContaining({ name: 'Emergency fund', kind: 'savings' }));
    await waitFor(() => expect(mockedPreview).toHaveBeenCalledWith(5, 9, 'untracked'));
    expect(screen.getByText('Emergency fund')).toBeVisible();
});

it('moves the other side with the arrow keys, but leaves the account picker’s to it', async () => {
    mockedPreview.mockResolvedValue(preview());
    render(<MoveBrandSheet brand={brand} accounts={accounts} onClose={jest.fn()} onMoved={jest.fn()} />);

    fireEvent.click(screen.getByRole('button', { name: 'Rainy day' }));
    fireEvent.keyDown(screen.getByRole('radio', { name: 'An account I don’t track' }), { key: 'ArrowUp' });

    expect(screen.getByRole('radio', { name: 'From an account' })).toHaveAttribute('aria-checked', 'true');

    // It opens the picker, which hides the rest from assistive tech while it's up
    fireEvent.keyDown(screen.getByLabelText('Which account'), { key: 'ArrowDown' });
    expect(screen.getByRole('radio', { name: 'From an account', hidden: true })).toHaveAttribute('aria-checked', 'true');
});
