import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { deleteBalanceCheck, getAccountActivity } from '@/Api/accounts';
import Activity from '../Activity';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api/accounts', () => ({ getAccountActivity: jest.fn(), deleteBalanceCheck: jest.fn() }));
// The real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }: { children?: React.ReactNode }) => <a {...props}>{children}</a>,
}));

const mockedActivity = getAccountActivity as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedDelete = deleteBalanceCheck as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
});

it('removes a typed balance without asking, then says so to the page', async () => {
    const onCheckRemoved = jest.fn();
    mockedActivity.mockResolvedValue({
        items: [
            { type: 'check', key: 'c-12', at: '2026-12-03T23:59:59Z', id: 12, balance: 12410, source: 'typed' },
            { type: 'check', key: 'c-13', at: '2026-12-01T10:00:00Z', id: 13, balance: 12000, source: 'sms' },
        ],
        next: null,
    });
    mockedDelete.mockResolvedValue({});

    render(<Activity accountId={3} version={0} isDebt={false} index={2} onCheckRemoved={onCheckRemoved} />);

    const remove = await screen.findByRole('button', { name: /Remove the balance of 12,410.00/ });
    // Only typed balances can be removed here
    expect(screen.getAllByRole('button', { name: /Remove the balance/ })).toHaveLength(1);

    fireEvent.click(remove);

    await waitFor(() => expect(onCheckRemoved).toHaveBeenCalled());
    expect(mockedDelete).toHaveBeenCalledWith(12);
});
