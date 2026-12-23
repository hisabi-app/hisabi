import { afterEach, beforeAll, beforeEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';

import type { Navigation } from '@/components/Shell/navigation';
import Authenticated from '../Authenticated';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

let mockNav: Navigation;

// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    Link: ({ children, href }: { children?: React.ReactNode; href: string }) => <a href={href}>{children}</a>,
    usePage: () => ({ url: '/accounts/3', props: { nav: mockNav } }),
    router: { reload: jest.fn() },
}));

jest.mock('@/Api', () => ({
    getAllBrands: jest.fn(() => Promise.resolve({ data: { allBrands: [] } })),
    createTransaction: jest.fn(),
}));

jest.mock('@/components/Global/SmsParser', () => ({
    __esModule: true,
    default: ({ open }: { open: boolean }) => (open ? <p>The SMS parser</p> : null),
}));

jest.mock('@/components/Global/Combobox', () => ({ __esModule: true, default: () => <div /> }));

// Radix's select scrolls its first option into view, which jsdom can't
beforeAll(() => {
    Element.prototype.scrollIntoView = jest.fn() as unknown as typeof Element.prototype.scrollIntoView;
});

beforeEach(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    mockNav = {
        stage: 'full',
        has_budgets: true,
        counts: { budgets: 0, brands: 0 },
        accounts: [
            { id: 3, name: 'Everyday', kind: 'current', group: 'cash', shown: 1200, is_debt: false, attention: false },
            { id: 5, name: 'Rainy day', kind: 'savings', group: 'cash', shown: 8000, is_debt: false, attention: false },
            { id: 7, name: 'Travel card', kind: 'credit_card', group: 'cards', shown: 300, is_debt: true, attention: false },
        ],
        last_account_id: 5,
    };
});

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
});

const page = (accountId?: number) =>
    render(
        <Authenticated accountId={accountId}>
            <p>The page</p>
        </Authenticated>,
    );

// The floating + (laptops) opens a menu; the dock's (phones) opens a sheet
const floatingAdd = () => screen.getAllByRole('button', { name: 'Add' }).find((button) => button.getAttribute('aria-haspopup') === 'menu')!;

// Add by hand reads the brands as it opens
const brandsRead = () => act(() => Promise.resolve());

const addFromMenu = async (entry: string) => {
    await userEvent.click(floatingAdd());
    fireEvent.click(screen.getByRole('menuitem', { name: entry }));
    await brandsRead();
};

it('floats one + over every page, beside the dock’s', () => {
    page();

    expect(floatingAdd()).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: 'Add' })).toHaveLength(2);
});

it('starts Add by hand on the account last used away from an account’s page', async () => {
    page();

    await addFromMenu('Add by hand');

    expect(screen.getByRole('dialog', { name: 'Add a transaction' })).toBeVisible();
    expect(screen.getByLabelText('Account')).toHaveTextContent('Rainy day');
});

it('starts Add by hand on the account whose page it is', async () => {
    page(3);

    await addFromMenu('Add by hand');

    expect(screen.getByRole('radio', { name: 'Expense' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByLabelText('Account')).toHaveTextContent('Everyday');
});

it('starts Transfer from the account whose page it is', async () => {
    page(3);

    await addFromMenu('Transfer');

    expect(screen.getByRole('radio', { name: 'Transfer' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByLabelText('From')).toHaveTextContent('Everyday');
    expect(screen.getByLabelText('To')).toHaveTextContent('Choose an account');
});

it('starts Transfer into a card on its page, from the account last used', async () => {
    page(7);

    await addFromMenu('Transfer');

    expect(screen.getByLabelText('From')).toHaveTextContent('Rainy day');
    expect(screen.getByLabelText('To')).toHaveTextContent('Travel card');
});

it('opens the SMS parser from the menu', async () => {
    page(3);

    await addFromMenu('Paste a bank SMS');

    expect(screen.getByText('The SMS parser')).toBeInTheDocument();
});

it('starts the dock’s Add by hand on the page’s account too', async () => {
    page(3);

    const dockAdd = screen.getAllByRole('button', { name: 'Add' }).find((button) => button !== floatingAdd())!;
    fireEvent.click(dockAdd);
    expect(screen.getByRole('button', { name: 'Transfer' })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Add by hand' }));
    await brandsRead();

    expect(screen.getByLabelText('Account')).toHaveTextContent('Everyday');
});
