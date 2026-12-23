import { afterEach, beforeAll, beforeEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import * as React from 'react';

import { CLOSE_DELAY, OPEN_DELAY } from '../AccountsItem';
import Sidebar from '../Sidebar';
import type { NavAccount, Navigation } from '../navigation';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

// The real package doesn't parse under jsdom/babel here; the page is the second account's. Link forwards its ref,
// as the real one does, for the panel's anchor.
jest.mock('@inertiajs/react', () => ({
    Link: jest
        .requireActual<typeof import('react')>('react')
        .forwardRef<HTMLAnchorElement, { children?: React.ReactNode }>(({ children, ...props }, ref) => (
            <a ref={ref} {...props}>
                {children}
            </a>
        )),
    usePage: () => ({ url: '/accounts/7?from=sidebar', props: {} }),
}));

beforeAll(() => {
    // jsdom has neither: Radix's popper measures its anchor with a ResizeObserver, and hover reads pointerType
    (globalThis as unknown as { ResizeObserver: unknown }).ResizeObserver = class {
        observe() {}
        unobserve() {}
        disconnect() {}
    };
    (window as unknown as { PointerEvent: unknown }).PointerEvent = class extends MouseEvent {
        pointerType: string;

        constructor(type: string, init: PointerEventInit = {}) {
            super(type, init);
            this.pointerType = init.pointerType ?? '';
        }
    };
});

// jsdom can't follow a link; a test that wants to know whether one was followed listens on the document first
const stayOnPage = (event: Event) => event.preventDefault();

beforeEach(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    window.addEventListener('click', stayOnPage);
});

afterEach(() => {
    cleanup();
    jest.useRealTimers();
    window.removeEventListener('click', stayOnPage);
});

// Whether a click on the element would follow its link
const follows = (element: HTMLElement): boolean => {
    let followed = false;
    const record = (event: Event) => {
        followed = !event.defaultPrevented;
    };
    document.addEventListener('click', record);
    fireEvent.click(element, { detail: 1 });
    document.removeEventListener('click', record);

    return followed;
};

const everyday: NavAccount = { id: 3, name: 'Everyday', kind: 'current', group: 'cash', shown: 12410.4, is_debt: false, attention: false };
const travelCard: NavAccount = { id: 7, name: 'Travel card', kind: 'credit_card', group: 'cards', shown: 3240, is_debt: true, attention: true };
const rainyDay: NavAccount = { id: 5, name: 'Rainy day', kind: 'savings', group: 'cash', shown: 800, is_debt: false, attention: false };

const nav = (accounts?: NavAccount[], netWorth?: number | null): Navigation => ({
    stage: 'full',
    has_budgets: true,
    counts: { budgets: 0, brands: 0 },
    accounts,
    net_worth: netWorth,
});

const item = () => screen.getByRole('link', { name: /^Accounts/ });
const panel = () => screen.getByRole('dialog', { name: 'Accounts' });

it('shows one Accounts item with the net worth, current on an account’s page, with the dot when one needs a look', () => {
    render(<Sidebar nav={nav([everyday, travelCard], 9170.4)} />);

    expect(item()).toHaveAttribute('href', '/accounts');
    expect(item()).toHaveAttribute('aria-current', 'page');
    expect(within(item()).getByText('9,170')).toBeVisible();
    expect(within(item()).getByRole('img', { name: 'An account needs a look' })).toBeInTheDocument();
    // The list waits in the panel
    expect(screen.queryByRole('link', { name: /Everyday/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
});

it('shows a net worth below zero with a minus, and no dot when nothing needs a look', () => {
    render(<Sidebar nav={nav([{ ...travelCard, attention: false }], -42000.6)} />);

    expect(within(item()).getByText('−42,001')).toBeVisible();
    expect(within(item()).queryByRole('img')).not.toBeInTheDocument();
});

it('hides the figure when an older server sends no net worth', () => {
    render(<Sidebar nav={nav([everyday])} />);

    expect(item()).toHaveTextContent(/^Accounts$/);
});

it('opens the panel after a moment on hover, not when the mouse only passes, and closes it when the mouse leaves', () => {
    jest.useFakeTimers();
    render(<Sidebar nav={nav([everyday, travelCard], 9170.4)} />);

    // Passing over it
    fireEvent.pointerEnter(item(), { pointerType: 'mouse' });
    act(() => jest.advanceTimersByTime(OPEN_DELAY - 50));
    fireEvent.pointerLeave(item(), { pointerType: 'mouse' });
    act(() => jest.advanceTimersByTime(OPEN_DELAY));
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();

    fireEvent.pointerEnter(item(), { pointerType: 'mouse' });
    act(() => jest.advanceTimersByTime(OPEN_DELAY));
    expect(panel()).toBeVisible();
    expect(item()).toHaveAttribute('aria-expanded', 'true');
    // Focus stays where it was
    expect(document.body).toHaveFocus();

    // Crossing to the panel keeps it open
    fireEvent.pointerLeave(item(), { pointerType: 'mouse' });
    fireEvent.pointerEnter(panel(), { pointerType: 'mouse' });
    act(() => jest.advanceTimersByTime(CLOSE_DELAY * 2));
    expect(panel()).toBeVisible();

    fireEvent.pointerLeave(panel(), { pointerType: 'mouse' });
    act(() => jest.advanceTimersByTime(CLOSE_DELAY));
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
});

it('opens on a click with every open account by group, each row on to its page; a click on the open item goes to Accounts', () => {
    render(<Sidebar nav={nav([everyday, rainyDay, travelCard], 9970.4)} />);

    // Closed: the click opens the panel instead of following the link
    expect(follows(item())).toBe(false);

    // In the Accounts page's order, each under its group's label
    const groups = within(panel()).getAllByRole('group');
    expect(groups.map((group) => group.querySelector('p')?.textContent)).toEqual(['Cash and bank', 'Cards']);

    const cash = within(panel()).getByRole('group', { name: 'Cash and bank' });
    expect(
        within(cash)
            .getAllByRole('link')
            .map((link) => link.getAttribute('href')),
    ).toEqual(['/accounts/3', '/accounts/5']);
    expect(within(cash).getByRole('link', { name: /Everyday/ })).toHaveTextContent('12,410');

    const card = within(within(panel()).getByRole('group', { name: 'Cards' })).getByRole('link', { name: /Travel card/ });
    expect(card).toHaveAttribute('href', '/accounts/7');
    expect(card).toHaveAttribute('aria-current', 'page');
    expect(card).toHaveTextContent('−3,240');
    expect(within(card).getByRole('img', { name: 'Needs a look' })).toBeInTheDocument();
    expect(within(panel()).getByRole('link', { name: 'All accounts' })).toHaveAttribute('href', '/accounts');

    // Open: the click follows the link, and the panel closes
    expect(follows(item())).toBe(true);
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
});

it('lists other assets under their own label, after property and before loans, as held', () => {
    const home: NavAccount = { id: 11, name: 'Home', kind: 'property', group: 'property', shown: 900000, is_debt: false, attention: false };
    const fees: NavAccount = {
        id: 12,
        name: 'School fees paid ahead',
        kind: 'other',
        group: 'other',
        shown: 12000,
        is_debt: false,
        attention: false,
    };
    const loan: NavAccount = { id: 13, name: 'Home loan', kind: 'loan', group: 'loans', shown: 600000, is_debt: true, attention: false };
    render(<Sidebar nav={nav([everyday, home, fees, loan], 324410.4)} />);

    fireEvent.click(item());

    expect(
        within(panel())
            .getAllByRole('group')
            .map((group) => group.querySelector('p')?.textContent),
    ).toEqual(['Cash and bank', 'Property', 'Other assets', 'Loans']);
    const row = within(within(panel()).getByRole('group', { name: 'Other assets' })).getByRole('link', { name: /School fees paid ahead/ });
    expect(row).toHaveAttribute('href', '/accounts/12');
    expect(row).toHaveTextContent('12,000');
    expect(row).not.toHaveTextContent('−');
});

it('closes when a row is chosen, on Escape and on a click outside', async () => {
    render(<Sidebar nav={nav([everyday, travelCard], 9170.4)} />);

    fireEvent.click(item(), { detail: 1 });
    expect(follows(within(panel()).getByRole('link', { name: /Everyday/ }))).toBe(true);
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();

    fireEvent.click(item(), { detail: 1 });
    fireEvent.keyDown(panel(), { key: 'Escape' });
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();

    fireEvent.click(item(), { detail: 1 });
    // Radix starts listening for clicks outside a tick after it opens
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
    fireEvent.pointerDown(document.body);
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
});

it('opens from the keyboard into the rows, moves with the arrows and gives focus back on Escape', async () => {
    render(<Sidebar nav={nav([everyday, travelCard], 9170.4)} />);

    item().focus();
    fireEvent.keyDown(item(), { key: 'Enter' });

    const rows = within(panel()).getAllByRole('link');
    expect(rows.map((row) => row.textContent?.replace(/[^A-Za-z ]/g, '').trim())).toEqual(['Everyday', 'Travel card', 'All accounts']);
    expect(rows[0]).toHaveFocus();

    fireEvent.keyDown(rows[0], { key: 'ArrowDown' });
    expect(rows[1]).toHaveFocus();
    fireEvent.keyDown(rows[1], { key: 'ArrowDown' });
    fireEvent.keyDown(rows[2], { key: 'ArrowDown' });
    expect(rows[0]).toHaveFocus();
    fireEvent.keyDown(rows[0], { key: 'ArrowUp' });
    expect(rows[2]).toHaveFocus();

    fireEvent.keyDown(rows[2], { key: 'Escape' });
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    await waitFor(() => expect(item()).toHaveFocus());

    // → opens it too, and ← comes back
    fireEvent.keyDown(item(), { key: 'ArrowRight' });
    expect(within(panel()).getAllByRole('link')[0]).toHaveFocus();
    fireEvent.keyDown(within(panel()).getAllByRole('link')[0], { key: 'ArrowLeft' });
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    await waitFor(() => expect(item()).toHaveFocus());
});

it('shows an account in another currency in the app’s, so the list adds up; with no rate yet, in its own', () => {
    render(
        <Sidebar
            nav={nav(
                [
                    { ...everyday, currency: 'AED', rate: 1 },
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
                ],
                79984.4,
            )}
        />,
    );

    fireEvent.click(item(), { detail: 1 });
    const links = within(panel()).getAllByRole('link');

    expect(within(links[0]).getByText('12,410')).toBeVisible();
    // Its own amount on hover
    expect(within(links[1]).getByText('67,574')).toHaveAttribute('title', 'USD 18,400.00');
    expect(links[1]).not.toHaveTextContent('USD');
    expect(within(links[2]).getByText('KWD')).toBeVisible();
    expect(links[2]).toHaveTextContent('KWD1,250');
});

it('is a plain link to the Accounts page with no accounts yet, so the first can be added', () => {
    render(<Sidebar nav={nav([], 0)} />);

    const link = screen.getByRole('link', { name: 'Accounts' });
    expect(link).toHaveAttribute('href', '/accounts');
    expect(link).not.toHaveAttribute('aria-haspopup');
    expect(link).toHaveTextContent(/^Accounts$/);

    expect(follows(link)).toBe(true);
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
});

it('leaves the Accounts item out when the server sends no accounts at all', () => {
    render(<Sidebar nav={nav(undefined)} />);

    expect(screen.queryByRole('link', { name: /Accounts/ })).not.toBeInTheDocument();
    expect(screen.getByRole('navigation', { name: 'Manage' })).toBeVisible();
});
