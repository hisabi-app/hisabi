import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { createCategory } from '@/Api';
import Create from '../Create';
import { categoryTypeOptions } from '../CategoryType';
import Edit from '../Edit';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api');

const mockedCreate = createCategory as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
});

const types = () => screen.getAllByRole('tab').map((tab) => tab.textContent);

it('offers every type until there’s an account', () => {
    expect(categoryTypeOptions(false).map((type) => type.value)).toEqual(['EXPENSES', 'INCOME', 'SAVINGS', 'INVESTMENT']);
    expect(categoryTypeOptions(false, 'SAVINGS').map((type) => type.value)).toEqual(['EXPENSES', 'INCOME', 'SAVINGS', 'INVESTMENT']);
});

it('leaves Savings and Investment out once there’s an account, but keeps a category’s own', () => {
    expect(categoryTypeOptions(true).map((type) => type.value)).toEqual(['EXPENSES', 'INCOME']);
    expect(categoryTypeOptions(true, 'EXPENSES').map((type) => type.value)).toEqual(['EXPENSES', 'INCOME']);
    expect(categoryTypeOptions(true, 'SAVINGS').map((type) => type.value)).toEqual(['EXPENSES', 'INCOME', 'SAVINGS']);
    expect(categoryTypeOptions(true, 'INVESTMENT').map((type) => type.value)).toEqual(['EXPENSES', 'INCOME', 'INVESTMENT']);
});

it('makes no new Savings or Investment category once there’s an account, and says why', () => {
    render(<Create showCreate hasAccounts onClose={jest.fn()} onCreate={jest.fn()} />);

    expect(types()).toEqual(['Expenses', 'Income']);
    expect(screen.getByText('Savings and investments are accounts now.')).toBeVisible();
});

it('offers all four without accounts, with no note', () => {
    render(<Create showCreate onClose={jest.fn()} onCreate={jest.fn()} />);

    expect(types()).toEqual(['Expenses', 'Income', 'Savings', 'Investment']);
    expect(screen.queryByText('Savings and investments are accounts now.')).not.toBeInTheDocument();
});

it('keeps a Savings category’s type on its form, beside Expenses and Income', () => {
    const category = { id: 4, name: 'Saving', type: 'SAVINGS', color: 'green', icon: 'piggy-bank', brandsCount: 1 };
    render(<Edit category={category} hasAccounts onUpdate={jest.fn()} onDelete={jest.fn()} onClose={jest.fn()} />);

    expect(types()).toEqual(['Expenses', 'Income', 'Savings']);
    expect(screen.getByRole('tab', { name: 'Savings' })).toHaveAttribute('aria-selected', 'true');
    expect(screen.getByText('Savings and investments are accounts now.')).toBeVisible();
});

it('says why the server refused a new category', async () => {
    mockedCreate.mockRejectedValue(
        Object.assign(new Error('Use a savings or investment account instead.'), { reason: 'Use a savings or investment account instead.' }),
    );
    render(<Create showCreate hasAccounts onClose={jest.fn()} onCreate={jest.fn()} />);

    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Rainy day' } });
    fireEvent.click(screen.getByRole('button', { name: 'Create' }));

    await waitFor(() => expect(screen.getByText('Use a savings or investment account instead.')).toBeVisible());
    expect(screen.getByRole('button', { name: 'Create' })).toBeEnabled();
});
