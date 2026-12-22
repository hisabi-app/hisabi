import { afterEach, beforeAll, expect, it } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, render, screen } from '@testing-library/react';
import * as React from 'react';

import AmountCard from '../AmountCard';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

beforeAll(() => {
    // jsdom has neither: useSize's ResizeObserver (never fires here, there's no chart) and CountUp's reduced-motion
    // check, which without it would animate the amount from zero instead of rendering it straight away
    (globalThis as unknown as { ResizeObserver: unknown }).ResizeObserver = class {
        observe() {}
        unobserve() {}
        disconnect() {}
    };
    window.matchMedia = ((query: string) => ({
        matches: true,
        media: query,
        onchange: null,
        addListener: () => {},
        removeListener: () => {},
        addEventListener: () => {},
        removeEventListener: () => {},
        dispatchEvent: () => false,
    })) as unknown as typeof window.matchMedia;
});

afterEach(cleanup);

it('prints the currency it is given, ahead of the amount', () => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    render(<AmountCard label="Index fund" total={18400} comparison={null} currency="USD" />);

    expect(screen.getByText('USD')).toBeVisible();
    expect(screen.getByText('18,400')).toBeVisible();
});

it('falls back to the app’s own currency without one', () => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    render(<AmountCard label="Spent so far" total={500} comparison={null} />);

    expect(screen.getByText('AED')).toBeVisible();
    expect(screen.getByText('500')).toBeVisible();
});
