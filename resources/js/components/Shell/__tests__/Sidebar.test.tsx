import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, render, screen, within } from '@testing-library/react';
import * as React from 'react';

import Sidebar from '../Sidebar';
import type { Navigation } from '../navigation';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

// The real package doesn't parse under jsdom/babel here; the page is the second account's
jest.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }: { children?: React.ReactNode }) => <a {...props}>{children}</a>,
    usePage: () => ({ url: '/accounts/7?from=sidebar', props: {} }),
}));

const nav = (accounts?: Navigation['accounts']): Navigation => ({ stage: 'full', has_budgets: true, counts: { budgets: 0, brands: 0 }, accounts });

afterEach(cleanup);

it('lists each open account with its whole balance, debts with a minus', () => {
    render(
        <Sidebar
            nav={nav([
                { id: 3, name: 'Everyday', kind: 'current', group: 'cash', shown: 12410.4, is_debt: false, attention: false },
                { id: 7, name: 'Travel card', kind: 'credit_card', group: 'cards', shown: 3240, is_debt: true, attention: true },
            ])}
        />,
    );

    const group = screen.getByRole('navigation', { name: 'Accounts' });
    const links = within(group).getAllByRole('link');

    expect(links.map((link) => link.getAttribute('href'))).toEqual(['/accounts/3', '/accounts/7']);
    expect(within(links[0]).getByText('12,410')).toBeVisible();
    expect(within(links[1]).getByText('−3,240')).toBeVisible();
    // The page's own account is highlighted, and one that needs a look says so
    expect(links[1]).toHaveAttribute('aria-current', 'page');
    expect(links[0]).not.toHaveAttribute('aria-current');
    expect(within(links[1]).getByRole('img', { name: 'Needs a look' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Accounts' })).toHaveAttribute('href', '/accounts');
});

it('shows an account in another currency in the app’s, so the list adds up; with no rate yet, in its own', () => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    render(
        <Sidebar
            nav={nav([
                {
                    id: 3,
                    name: 'Everyday',
                    kind: 'current',
                    group: 'cash',
                    shown: 12410.4,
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
                    balance_main: 67574,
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
                    rate: null,
                },
            ])}
        />,
    );

    const links = within(screen.getByRole('navigation', { name: 'Accounts' })).getAllByRole('link');

    expect(within(links[0]).getByText('12,410')).toBeVisible();
    // Its own amount on hover
    expect(within(links[1]).getByText('67,574')).toHaveAttribute('title', 'USD 18,400.00');
    expect(links[1]).not.toHaveTextContent('USD');
    expect(within(links[2]).getByText('KWD')).toBeVisible();
    expect(links[2]).toHaveTextContent('KWD1,250');
});

it('shows only the Accounts label with no accounts yet, so the first can be added', () => {
    render(<Sidebar nav={nav([])} />);

    expect(screen.getByRole('link', { name: 'Accounts' })).toHaveAttribute('href', '/accounts');
    expect(screen.queryByRole('navigation', { name: 'Accounts' })).not.toBeInTheDocument();
});

it('leaves the Accounts group out when the server sends no accounts at all', () => {
    render(<Sidebar nav={nav(undefined)} />);

    expect(screen.queryByRole('link', { name: 'Accounts' })).not.toBeInTheDocument();
    expect(screen.queryByRole('navigation', { name: 'Accounts' })).not.toBeInTheDocument();
    expect(screen.getByRole('navigation', { name: 'Manage' })).toBeVisible();
});
