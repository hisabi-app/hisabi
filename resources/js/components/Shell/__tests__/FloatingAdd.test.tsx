import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';

import FloatingAdd from '../FloatingAdd';
import type { NavAccount } from '../navigation';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

afterEach(cleanup);

const everyday: NavAccount = { id: 3, name: 'Everyday', kind: 'current', group: 'cash', shown: 1200, is_debt: false, attention: false };
const travelCard: NavAccount = { id: 7, name: 'Travel card', kind: 'credit_card', group: 'cards', shown: 300, is_debt: true, attention: false };

const openMenu = async () => {
    await userEvent.click(screen.getByRole('button', { name: 'Add' }));

    return screen.getAllByRole('menuitem').map((item) => item.textContent);
};

it('opens the Add menu: paste an SMS, add by hand, and a transfer between two open accounts', async () => {
    render(<FloatingAdd accounts={[everyday, travelCard]} onAdd={jest.fn()} />);

    expect(await openMenu()).toEqual(['Paste a bank SMS', 'Add by hand', 'Transfer']);
});

it('leaves Transfer out until there are two open accounts to move between', async () => {
    render(<FloatingAdd accounts={[]} onAdd={jest.fn()} />);
    expect(await openMenu()).toEqual(['Paste a bank SMS', 'Add by hand']);
    cleanup();

    render(<FloatingAdd accounts={[everyday]} onAdd={jest.fn()} />);
    expect(await openMenu()).toEqual(['Paste a bank SMS', 'Add by hand']);
});

it('asks for each, on the page’s own account', async () => {
    const onAdd = jest.fn();
    render(<FloatingAdd accounts={[everyday, travelCard]} accountId={7} onAdd={onAdd} />);

    await openMenu();
    fireEvent.click(screen.getByRole('menuitem', { name: 'Transfer' }));
    expect(onAdd).toHaveBeenLastCalledWith({ kind: 'manual', mode: 'transfer', accountId: 7 });

    await openMenu();
    fireEvent.click(screen.getByRole('menuitem', { name: 'Add by hand' }));
    expect(onAdd).toHaveBeenLastCalledWith({ kind: 'manual', accountId: 7 });

    await openMenu();
    fireEvent.click(screen.getByRole('menuitem', { name: 'Paste a bank SMS' }));
    expect(onAdd).toHaveBeenLastCalledWith({ kind: 'sms' });
});

it('asks without an account away from an account’s page', async () => {
    const onAdd = jest.fn();
    render(<FloatingAdd accounts={[everyday, travelCard]} onAdd={onAdd} />);

    await openMenu();
    fireEvent.click(screen.getByRole('menuitem', { name: 'Add by hand' }));

    expect(onAdd).toHaveBeenCalledWith({ kind: 'manual' });
});
