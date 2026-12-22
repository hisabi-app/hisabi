import { afterEach, beforeAll, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, render, screen } from '@testing-library/react';
import * as React from 'react';

import Insights, { insightHref } from '../Insights';
import type { Insight } from '../types';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }: { children?: React.ReactNode }) => <a {...props}>{children}</a>,
}));

beforeAll(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
});

afterEach(cleanup);

const savings = { id: 4, name: 'Saving', color: 'green', icon: 'piggy-bank' };

it('leads savings moved into an account to that account', () => {
    const saved: Insight = { kind: 'saved', category: null, account: { id: 6, name: 'Rainy day' }, total: 2000, last_at: '2026-12-01' };

    expect(insightHref(saved)).toBe('/accounts/6');

    render(<Insights insights={[saved]} index={0} />);
    expect(screen.getByRole('link', { name: /You saved AED 2,000/ })).toHaveAttribute('href', '/accounts/6');
});

it('keeps leading savings in a category to its transactions', () => {
    expect(insightHref({ kind: 'saved', category: savings, account: null, total: 2000, last_at: null })).toBe('/transactions?category=4');
    // From a server that doesn't send the account yet
    expect(insightHref({ kind: 'saved', category: savings, total: 2000, last_at: null })).toBe('/transactions?category=4');
    // A category wins when both come
    expect(insightHref({ kind: 'saved', category: savings, account: { id: 6, name: 'Rainy day' }, total: 2000, last_at: null })).toBe(
        '/transactions?category=4',
    );
});

it('leads the other insights where they did', () => {
    expect(insightHref({ kind: 'top_brand', brand: { id: 9, name: 'Carrefour' }, category: null, total: 900, count: 4 })).toBe(
        '/transactions?brand=9',
    );
    expect(insightHref({ kind: 'category_up', category: { ...savings, id: 2 }, difference: 300, total: 1200 })).toBe('/transactions?category=2');
});
