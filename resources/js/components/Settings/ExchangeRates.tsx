import { useEffect, useState } from 'react';
import { format } from 'date-fns';

import { dayLabel, lacksRate } from '@/components/Accounts/format';
import type { Currencies, TypedRate } from '@/components/Accounts/types';
import type { NavAccount } from '@/components/Shell/navigation';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import Panel from '@/components/Wallet/Panel';
import { currencyName, mainCurrency } from '@/components/Wallet/format';
import { currencyError, getCurrencies, saveExchangeRate } from '@/Api/currencies';
import { Feedback, useMessage } from './Feedback';

// Needs you's Set lands here: /settings#rates
export const RATES_ID = 'rates';

// The owner's own day, which the server's clock may not agree with
const today = () => format(new Date(), 'yyyy-MM-dd');

type Priced = Pick<NavAccount, 'shown' | 'currency' | 'rate' | 'balance_main'>;

export interface RateRowData {
    currency: string;
    // The latest rate typed for it; null when it has none at all yet
    typed: TypedRate | null;
}

// What the panel lists, once each and by code, so a row stays put once it's saved: the currencies typed before (the
// latest of each) and those open accounts are in that have no rate at all
export const rateRows = (typed: TypedRate[], accounts: Priced[], main: string): RateRowData[] => {
    const rows = new Map<string, RateRowData>();

    typed.forEach((rate) => {
        const current = rows.get(rate.currency)?.typed;
        if (!current || rate.day >= current.day) rows.set(rate.currency, { currency: rate.currency, typed: rate });
    });
    accounts.forEach((account) => {
        if (account.currency && lacksRate(account, main) && !rows.has(account.currency))
            rows.set(account.currency, { currency: account.currency, typed: null });
    });
    rows.delete(main);

    return [...rows.values()].sort((a, b) => a.currency.localeCompare(b.currency));
};

// A typed rate shows the number as typed: 11.95, not 11.9500000000
const asTyped = (rate: number | string): string => String(Number(rate));

function RateRow({ row, main, onSaved }: { row: RateRowData; main: string; onSaved: (rate: TypedRate) => void }) {
    const [value, setValue] = useState(row.typed ? asTyped(row.typed.rate) : '');
    const [saved, setSaved] = useState<TypedRate | null>(row.typed);
    const [saving, setSaving] = useState(false);
    const [message, setMessage] = useMessage();
    const valid = value.trim() !== '' && Number.isFinite(Number(value)) && Number(value) > 0;
    const name = currencyName(row.currency);
    const inputId = `rate-${row.currency}`;

    const save = (event: React.FormEvent) => {
        event.preventDefault();
        if (!valid || saving) return;

        setSaving(true);
        saveExchangeRate(row.currency, Number(value))
            .then((result: { rate?: TypedRate } | undefined) => {
                // The day it was saved for, as the server says; the owner's own today without it
                const rate = result?.rate?.day ? result.rate : { currency: row.currency, rate: Number(value), day: today() };
                setSaved(rate);
                setMessage({ kind: 'ok', text: 'Saved' });
                onSaved(rate);
            })
            .catch((reason: unknown) => setMessage({ kind: 'error', text: currencyError(reason, 'Couldn’t save the rate. Try again.') }))
            .finally(() => setSaving(false));
    };

    return (
        <form onSubmit={save} className="grid gap-x-4 gap-y-2 border-t py-3 first:border-t-0 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center">
            <div className="min-w-0">
                <label htmlFor={inputId} className="block truncate font-semibold">
                    {row.currency}
                    {name && <span className="font-normal text-muted-foreground"> · {name}</span>}
                </label>
                <p className="text-[12.5px] text-muted-foreground">
                    {saved ? `Typed on ${dayLabel(saved.day)}` : <span className="font-semibold text-warning">No rate yet</span>}
                </p>
            </div>
            <div className="flex items-center gap-2">
                <div className="relative min-w-0 flex-1 sm:w-40 sm:flex-none">
                    <span className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-[13px] font-semibold text-muted-foreground">
                        {main}
                    </span>
                    <Input
                        id={inputId}
                        type="number"
                        inputMode="decimal"
                        min={0}
                        step="any"
                        placeholder="0.00"
                        aria-label={`${main} for 1 ${row.currency}`}
                        value={value}
                        onChange={(event) => setValue(event.target.value)}
                        className="pl-12 font-rounded tabular"
                    />
                </div>
                <Button type="submit" variant="secondary" disabled={!valid || saving}>
                    {saving ? 'Saving…' : 'Save'}
                </Button>
            </div>
            {message && (
                <div className="sm:col-span-2">
                    <Feedback message={message} />
                </div>
            )}
        </form>
    );
}

interface ExchangeRatesProps {
    // The open accounts (the sidebar's), for the currencies they're in that have no rate at all
    accounts: NavAccount[];
    index: number;
    // After a rate is saved: balances in that currency and net worth change
    onSaved?: () => void;
}

// Settings → Exchange rates, only when there's one to type (a currency with no rate at all) or one typed already:
// what 1 of each is worth in the app's currency, for currencies the app can't look up
export default function ExchangeRates({ accounts, index, onSaved }: ExchangeRatesProps) {
    const [data, setData] = useState<Currencies | null>(null);
    const [loaded, setLoaded] = useState(false);
    // Saved here since: a currency stays listed once its accounts have a rate
    const [typedHere, setTypedHere] = useState<TypedRate[]>([]);

    useEffect(() => {
        let cancelled = false;

        getCurrencies()
            .then((loadedData: Currencies) => !cancelled && setData(loadedData))
            // Without the typed rates, the currencies that need one still show
            .catch(() => undefined)
            .finally(() => !cancelled && setLoaded(true));

        return () => {
            cancelled = true;
        };
    }, []);

    const main = data?.main || mainCurrency();
    const rows = loaded ? rateRows([...(data?.typed ?? []), ...typedHere], accounts, main) : [];
    const shown = rows.length > 0;

    // Needs you's Set opens Settings at #rates: once the rows are in, bring them into view, the cursor in the first
    useEffect(() => {
        if (!shown || window.location.hash !== `#${RATES_ID}`) return;

        const panel = document.getElementById(RATES_ID);
        panel?.scrollIntoView?.({ block: 'start' });
        panel?.querySelector('input')?.focus({ preventScroll: true });
    }, [shown]);

    if (!shown) return null;

    return (
        <Panel id={RATES_ID} title="Exchange rates" index={index} className="scroll-mt-6">
            <p className="max-w-md text-muted-foreground">What 1 of each is worth in {main}, for currencies Hisabi can’t look up.</p>
            <div className="mt-2">
                {rows.map((row) => (
                    <RateRow
                        key={row.currency}
                        row={row}
                        main={main}
                        onSaved={(rate) => {
                            setTypedHere((current) => [...current.filter((typed) => typed.currency !== rate.currency), rate]);
                            onSaved?.();
                        }}
                    />
                ))}
            </div>
        </Panel>
    );
}
