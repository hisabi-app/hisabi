import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, render, screen } from '@testing-library/react';
import * as React from 'react';

import Home from '../Home';
import TransactionsIndex from '../Transaction/Index';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    Head: () => null,
    usePage: () => ({ url: '/', props: { nav: { accounts: [] } } }),
    router: { reload: jest.fn(), visit: jest.fn() },
}));

// The page alone: the layout's floating + is the one way to Add now
jest.mock('@/Layouts/Authenticated', () => ({
    __esModule: true,
    default: ({ children }: { children: React.ReactNode }) => <>{children}</>,
}));

jest.mock('@/Api', () => ({
    getAllBrands: jest.fn(() => Promise.resolve({ data: { allBrands: [] } })),
    getTransactions: jest.fn(() => Promise.resolve({ data: { transactions: { data: [], paginatorInfo: { hasMorePages: false } } } })),
}));
jest.mock('@/Api/categories', () => ({ getAllCategories: jest.fn(() => Promise.resolve({ data: { allCategories: [] } })) }));
jest.mock('@/Api/home', () => ({
    getHome: jest.fn(() =>
        Promise.resolve({
            stage: 'early',
            needs_you: { brands: { count: 0, items: [] }, budgets: [], unparsed_sms: 0, no_brand: 0 },
            month: {},
            insights: [],
            budgets: [],
            goals: [],
            recent: [],
            suggestion: null,
        }),
    ),
}));

// The home's cards have their own tests
jest.mock('@/components/Home/MonthCard', () => ({ __esModule: true, default: () => null }));
jest.mock('@/components/Home/NeedsYou', () => ({ __esModule: true, default: () => null }));

afterEach(cleanup);

it('leaves Add out of the home’s header', async () => {
    render(<Home auth={{}} />);

    expect(await screen.findByRole('heading', { level: 1 })).toBeVisible();
    expect(screen.queryByRole('button', { name: /^Add/ })).not.toBeInTheDocument();
});

it('leaves Add out of the Transactions header', async () => {
    render(<TransactionsIndex auth={{}} />);

    expect(await screen.findByRole('heading', { level: 1, name: 'Transactions' })).toBeVisible();
    expect(await screen.findByText(/No transactions|Nothing/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Add/ })).not.toBeInTheDocument();
});
