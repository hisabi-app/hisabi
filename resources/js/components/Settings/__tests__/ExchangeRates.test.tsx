import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import * as React from 'react';

import { CurrencyRequestError, getCurrencies, saveExchangeRate } from '@/Api/currencies';
import type { NavAccount } from '@/components/Shell/navigation';
import ExchangeRates, { rateRows } from '../ExchangeRates';

// The panel is built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api/currencies', () => {
    const actual = jest.requireActual<typeof import('@/Api/currencies')>('@/Api/currencies');

    return { ...actual, getCurrencies: jest.fn(), saveExchangeRate: jest.fn() };
});
// Panel imports Link from it; the real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }: { children?: React.ReactNode }) => <a {...props}>{children}</a>,
}));

const mockedGet = getCurrencies as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;
const mockedSave = saveExchangeRate as unknown as jest.Mock<(...args: unknown[]) => Promise<unknown>>;

const account = (overrides: Partial<NavAccount>): NavAccount => ({
    id: 3,
    name: 'Everyday',
    kind: 'current',
    group: 'cash',
    shown: 12410,
    is_debt: false,
    attention: false,
    currency: 'AED',
    rate: 1,
    balance_main: 12410,
    ...overrides,
});

const everyday = account({});
const wise = account({ id: 12, name: 'Wise', currency: 'USD', rate: 3.6725, balance_main: 67574 });
const kuwait = account({ id: 14, name: 'Kuwait', currency: 'KWD', rate: null, balance_main: null, shown: 1250 });

const currencies = (typed: { currency: string; rate: number; day: string }[] = []) => ({ main: 'AED', options: ['AED', 'USD', 'KWD', 'EGP'], typed });

beforeEach(() => {
    (window as unknown as { AppCurrency: string }).AppCurrency = 'AED';
    window.location.hash = '';
});

afterEach(() => {
    cleanup();
    jest.clearAllMocks();
});

describe('which currencies it lists', () => {
    it('lists each currency with no rate at all and each one typed, once each and by code', () => {
        const rows = rateRows(
            [
                { currency: 'EGP', rate: 0.075, day: '2026-12-01' },
                { currency: 'EGP', rate: 0.076, day: '2026-12-20' },
            ],
            [everyday, wise, kuwait, account({ id: 15, currency: 'KWD', rate: null, balance_main: null })],
            'AED',
        );

        expect(rows).toEqual([
            { currency: 'EGP', typed: { currency: 'EGP', rate: 0.076, day: '2026-12-20' } },
            { currency: 'KWD', typed: null },
        ]);
    });

    it('lists nothing when every currency is looked up', () => {
        expect(rateRows([], [everyday, wise], 'AED')).toEqual([]);
    });
});

it('stays out of Settings while no currency needs a rate typed and none was', async () => {
    mockedGet.mockResolvedValue(currencies());

    const { container } = render(<ExchangeRates accounts={[everyday, wise]} index={3} />);

    await waitFor(() => expect(mockedGet).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
});

it('asks for a rate for a currency that has none, and saves it', async () => {
    mockedGet.mockResolvedValue(currencies());
    mockedSave.mockResolvedValue({});
    const onSaved = jest.fn();

    render(<ExchangeRates accounts={[everyday, wise, kuwait]} index={3} onSaved={onSaved} />);

    expect(await screen.findByRole('heading', { name: 'Exchange rates' })).toBeVisible();
    expect(screen.getByText('What 1 of each is worth in AED, for currencies Hisabi can’t look up.')).toBeVisible();
    expect(screen.getByText('No rate yet')).toHaveClass('text-warning');
    // Dollars are looked up: only dinars are listed
    expect(screen.queryByLabelText('AED for 1 USD')).not.toBeInTheDocument();

    const input = screen.getByLabelText('AED for 1 KWD');
    expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();

    fireEvent.change(input, { target: { value: '11.95' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(mockedSave).toHaveBeenCalledWith('KWD', 11.95));
    expect(await screen.findByText('Saved')).toBeVisible();
    expect(screen.getByText(/^Typed on /)).toBeVisible();
    expect(onSaved).toHaveBeenCalled();
});

it('keeps a currency listed once its accounts have a rate', async () => {
    mockedGet.mockResolvedValue(currencies());
    mockedSave.mockResolvedValue({});

    const { rerender } = render(<ExchangeRates accounts={[everyday, kuwait]} index={3} />);

    fireEvent.change(await screen.findByLabelText('AED for 1 KWD'), { target: { value: '11.95' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    await screen.findByText('Saved');

    // The sidebar's accounts come back with the rate
    rerender(<ExchangeRates accounts={[everyday, { ...kuwait, rate: 11.95, balance_main: 14937.5 }]} index={3} />);

    expect(screen.getByLabelText('AED for 1 KWD')).toHaveValue(11.95);
    expect(screen.getByText('Saved')).toBeVisible();
});

it('shows the rates typed before, as typed', async () => {
    mockedGet.mockResolvedValue(currencies([{ currency: 'EGP', rate: 0.075, day: '2025-11-30' }]));

    render(<ExchangeRates accounts={[everyday]} index={3} />);

    expect(await screen.findByLabelText('AED for 1 EGP')).toHaveValue(0.075);
    expect(screen.getByText('Typed on 30 Nov 2025')).toBeVisible();
});

it('says why the server refused a rate', async () => {
    mockedGet.mockResolvedValue(currencies());
    mockedSave.mockRejectedValue(new CurrencyRequestError('Invalid', 422, { rate: ['The rate must be greater than 0.'] }));

    render(<ExchangeRates accounts={[kuwait]} index={3} />);

    fireEvent.change(await screen.findByLabelText('AED for 1 KWD'), { target: { value: '11.95' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('The rate must be greater than 0.');
});

it('still asks for the rates needed when the typed ones can’t be loaded', async () => {
    mockedGet.mockRejectedValue(new Error('network error'));

    render(<ExchangeRates accounts={[kuwait]} index={3} />);

    expect(await screen.findByLabelText('AED for 1 KWD')).toBeVisible();
});

it('brings the rates into view when Needs you’s Set opened Settings at them', async () => {
    mockedGet.mockResolvedValue(currencies());
    window.location.hash = '#rates';
    const scrolled = jest.fn();
    Element.prototype.scrollIntoView = scrolled as unknown as typeof Element.prototype.scrollIntoView;

    render(<ExchangeRates accounts={[kuwait]} index={3} />);

    const panel = await screen.findByRole('heading', { name: 'Exchange rates' });
    expect(panel.closest('section')).toHaveAttribute('id', 'rates');
    expect(scrolled).toHaveBeenCalled();
    expect(within(panel.closest('section') as HTMLElement).getByLabelText('AED for 1 KWD')).toHaveFocus();
});
