import { useEffect, useRef, useState } from 'react';
import { format } from 'date-fns';
import { CaretDownIcon, XIcon } from '@phosphor-icons/react';

import { Button } from '@/components/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Sheet, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { amount, currencyName, isForeign, mainCurrency } from '@/components/Wallet/format';
import { AccountRequestError, assignPastTransactions, createAccount, updateAccount } from '@/Api/accounts';
import { getCurrencies } from '@/Api/currencies';
import { cn } from '@/lib/utils';
import { countOf } from './format';
import KindTile from './KindTile';
import { balanceWord, hasDueDay, hasNumbers, KINDS, kindLook } from './kinds';
import type { Account, AccountInput, AccountKind, Currencies, PastTransactions, SavedAccount } from './types';

// The owner's own day, which the server's clock may not agree with
const today = () => format(new Date(), 'yyyy-MM-dd');
const now = () => format(new Date(), 'HH:mm:ss');

const NUMBER = /^\d{3,6}$/;

const PLACEHOLDERS: Record<AccountKind, string> = {
    current: 'e.g. Everyday',
    savings: 'e.g. Rainy day',
    cash: 'e.g. Wallet',
    credit_card: 'e.g. Travel card',
    investment: 'e.g. Index funds',
    property: 'e.g. Home',
    other: 'e.g. Rent deposit',
    loan: 'e.g. Home finance',
};

interface Form {
    kind: AccountKind | null;
    name: string;
    numbers: string[];
    // Digits typed but not yet a chip
    pending: string;
    balance: string;
    on: string;
    creditLimit: string;
    statementDay: string;
    dueDay: string;
    exclude: boolean;
    currency: string;
}

const formFor = (account: Account | null, numbers: string[] = [], kind: AccountKind | null = null): Form => ({
    kind: account?.kind ?? kind,
    name: account?.name ?? '',
    numbers: account?.numbers ?? numbers,
    pending: '',
    balance: '',
    on: today(),
    creditLimit: account?.credit_limit != null ? String(account.credit_limit) : '',
    statementDay: account?.statement_day ? String(account.statement_day) : '',
    dueDay: account?.due_day ? String(account.due_day) : '',
    exclude: account?.exclude_from_totals ?? false,
    // A new account starts in the app's currency
    currency: account?.currency ?? mainCurrency(),
});

const isDay = (value: string) => value === '' || (Number.isInteger(Number(value)) && Number(value) >= 1 && Number(value) <= 31);

type Step = 'kind' | 'fields' | 'past';

interface AccountSheetProps {
    open: boolean;
    // The account to change; a new one without it
    account: Account | null;
    // A new account's numbers to start with, e.g. a new card from Needs you
    numbers?: string[];
    // A new account's kind to start with (still changeable), e.g. savings for a Savings brand moving onto one
    kind?: AccountKind;
    // Its currency can't change once it has transactions (the server refuses too, with a 422 on currency)
    hasTransactions?: boolean;
    onClose: () => void;
    // Called once the account is saved (and any earlier transactions are moved onto it, or not)
    onSaved: (account: Account) => void;
}

// Add an account (pick the kind, then only its fields) or edit one; afterwards, offer the earlier transactions its numbers name
export default function AccountSheet({
    open,
    account,
    numbers: startNumbers,
    kind: startKind,
    hasTransactions = false,
    onClose,
    onSaved,
}: AccountSheetProps) {
    const [wasOpen, setWasOpen] = useState(false);
    const [step, setStep] = useState<Step>('kind');
    const [form, setForm] = useState<Form>(() => formFor(account, startNumbers, startKind));
    const [more, setMore] = useState(false);
    const [numberHint, setNumberHint] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const [saved, setSaved] = useState<Account | null>(null);
    const [past, setPast] = useState<PastTransactions | null>(null);
    // The currencies an account can be in, asked for once More is opened
    const [currencies, setCurrencies] = useState<string[] | null>(null);
    const numbersInput = useRef<HTMLInputElement>(null);

    // Start fresh each time it opens; while it slides out it keeps what it showed
    if (open !== wasOpen) {
        setWasOpen(open);
        if (open) {
            setStep(account || startKind ? 'fields' : 'kind');
            setForm(formFor(account, startNumbers, startKind));
            // Open when there's something set in it: left out of net worth, or another currency than the app's
            setMore(Boolean(account?.exclude_from_totals) || isForeign(account?.currency));
            setNumberHint(null);
            setErrors({});
            setError(null);
            setSaved(null);
            setPast(null);
        }
    }

    const set = <K extends keyof Form>(key: K, value: Form[K]) => setForm((current) => ({ ...current, [key]: value }));

    useEffect(() => {
        if (!open || !more || currencies !== null) return;

        let cancelled = false;
        getCurrencies()
            .then((loaded: Currencies) => !cancelled && setCurrencies(loaded.options ?? []))
            // Without the list, the account's own currency is still the one choice
            .catch(() => !cancelled && setCurrencies([]));

        return () => {
            cancelled = true;
        };
    }, [open, more, currencies]);

    // Saved already (the offer of earlier transactions is up): closing keeps the account
    const close = () => (saved ? onSaved(saved) : onClose());

    const pickKind = (kind: AccountKind) => {
        setForm((current) => ({ ...current, kind }));
        setStep('fields');
    };

    // Adds the valid numbers; returns the list, or null when one isn't a number an SMS could show
    const addNumbers = (values: string[]): string[] | null => {
        const next = [...form.numbers];
        let bad = false;

        for (const value of values) {
            if (value === '') continue;
            if (!NUMBER.test(value)) {
                bad = true;
                continue;
            }
            if (!next.includes(value)) next.push(value);
        }

        setForm((current) => ({ ...current, numbers: next }));
        setNumberHint(bad ? 'Use the 3 to 6 digits the SMS shows, like 5678.' : null);
        setErrors((current) => withoutNumbers(current));

        return bad ? null : next;
    };

    // Anything that isn't a digit (a space, a comma, the X's of "XXXX5678") ends a number
    const typeNumber = (value: string) => {
        const parts = value.split(/\D+/);
        if (parts.length > 1) addNumbers(parts.slice(0, -1));
        else setNumberHint(null);
        set('pending', parts[parts.length - 1]);
    };

    const commitPending = (): string[] | null => {
        if (form.pending === '') return form.numbers;

        const next = addNumbers([form.pending]);
        if (next) set('pending', '');

        return next;
    };

    const removeNumber = (number: string) => {
        set(
            'numbers',
            form.numbers.filter((value) => value !== number),
        );
        setErrors((current) => withoutNumbers(current));
    };

    const onNumberKey = (event: React.KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'Enter' || event.key === ',' || event.key === ' ') {
            event.preventDefault();
            commitPending();
        } else if (event.key === 'Backspace' && form.pending === '' && form.numbers.length > 0) {
            removeNumber(form.numbers[form.numbers.length - 1]);
        }
    };

    const kind = form.kind ?? 'current';
    const word = balanceWord(kind);
    const currency = form.currency;
    const currencyChoices = [form.currency, ...(currencies ?? [])].filter((code, index, all) => code && all.indexOf(code) === index);
    const currencyLocked = account !== null && hasTransactions;
    const balanceOk = form.balance.trim() === '' || Number.isFinite(Number(form.balance));
    const limitOk = form.creditLimit.trim() === '' || Number(form.creditLimit) >= 0;
    const valid =
        form.kind !== null && form.name.trim() !== '' && isDay(form.statementDay) && isDay(form.dueDay) && balanceOk && limitOk && form.on <= today();

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        if (!valid || saving || !form.kind) return;

        const numbers = hasNumbers(kind) ? commitPending() : [];
        if (numbers === null) return;

        // `time` isn't in AccountInput's own contract: it rides along only when the balance is typed for today
        const input: AccountInput & { time?: string } = {
            name: form.name.trim(),
            kind,
            numbers,
            credit_limit: kind === 'credit_card' && form.creditLimit.trim() !== '' ? Number(form.creditLimit) : null,
            statement_day: kind === 'credit_card' && form.statementDay !== '' ? Number(form.statementDay) : null,
            due_day: hasDueDay(kind) && form.dueDay !== '' ? Number(form.dueDay) : null,
            exclude_from_totals: form.exclude,
        };
        // Sent for a new account, and for an edit only when it changed
        if (form.currency && (!account || form.currency !== account.currency)) input.currency = form.currency;
        if (!account && form.balance.trim() !== '') {
            input.balance = Number(form.balance);
            input.on = form.on;
            // Typed for today: sits at this moment, not the day's end, so a later transaction the same day still counts
            if (form.on === today()) input.time = now();
        }

        setSaving(true);
        setErrors({});
        setError(null);
        (account ? updateAccount(account.id, input) : createAccount(input))
            .then((result: SavedAccount) => {
                if (result.past?.count > 0) {
                    setSaved(result.account);
                    setPast(result.past);
                    setStep('past');
                } else {
                    onSaved(result.account);
                }
            })
            .catch((reason: unknown) => {
                if (reason instanceof AccountRequestError && reason.status === 422) {
                    setErrors(reason.errors as Record<string, string[]>);
                    // The currency's own words sit under it, in More
                    if ((reason.errors as Record<string, string[]>).currency) setMore(true);
                    // The fields below say most; anything else goes in the line above the buttons
                    const other = Object.entries(reason.errors as Record<string, string[]>).find(
                        ([key]) => !SHOWN_BY_FIELDS.some((field) => key === field || key.startsWith(`${field}.`)),
                    );
                    setError(other?.[1]?.[0] ?? null);
                } else {
                    setError(`Couldn’t ${account ? 'save' : 'add'} the account. Try again.`);
                }
            })
            .finally(() => setSaving(false));
    };

    const assign = () => {
        if (!saved || saving) return;

        setSaving(true);
        setError(null);
        assignPastTransactions(saved.id)
            .then((result: { account: Account }) => onSaved(result.account))
            .catch(() => setError('Couldn’t move them. Try again.'))
            .finally(() => setSaving(false));
    };

    const fieldError = (field: string) => {
        const message = Object.entries(errors).find(([key]) => key === field || key.startsWith(`${field}.`))?.[1]?.[0];

        return message ? <p className="text-[12.5px] text-destructive">{message}</p> : null;
    };

    const numbersProblem = numberHint ?? Object.entries(errors).find(([key]) => key === 'numbers' || key.startsWith('numbers.'))?.[1]?.[0] ?? null;

    return (
        <Sheet open={open} onOpenChange={(isOpen) => !isOpen && close()}>
            <SheetContent side="right" className="gap-0 overflow-y-auto p-0 sm:max-w-[420px]">
                {step === 'kind' && (
                    <div className="grid gap-5 p-5 pt-[18px]">
                        <div className="grid gap-1 pr-10">
                            <SheetTitle className="text-xl font-bold tracking-[-0.02em]">Add an account</SheetTitle>
                            <SheetDescription>What kind is it?</SheetDescription>
                        </div>
                        <div className="grid grid-cols-2 gap-2.5">
                            {KINDS.map((look, index) => (
                                <button
                                    key={look.kind}
                                    type="button"
                                    onClick={() => pickKind(look.kind)}
                                    className="rise grid content-start justify-items-start gap-3 rounded-2xl bg-card p-3.5 text-left ring-1 ring-border ring-inset transition-[background-color,transform] duration-150 ease-out-quint hover:bg-secondary/60 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none active:scale-[0.98]"
                                    style={{ '--i': index } as React.CSSProperties}
                                >
                                    <KindTile kind={look.kind} />
                                    <span className="grid gap-0.5">
                                        <span className="font-semibold">{look.label}</span>
                                        <span className="text-[12.5px] leading-snug text-muted-foreground">{look.hint}</span>
                                    </span>
                                </button>
                            ))}
                        </div>
                    </div>
                )}

                {step === 'fields' && (
                    <form onSubmit={submit} className="flex flex-1 flex-col gap-5 p-5 pt-[18px]">
                        <div className="grid gap-1 pr-10">
                            <SheetTitle className="text-xl font-bold tracking-[-0.02em]">{account ? 'Edit account' : 'Add an account'}</SheetTitle>
                            <SheetDescription className="sr-only">{kindLook(kind).label}</SheetDescription>
                        </div>

                        <div className="flex items-center gap-2.5">
                            <KindTile kind={kind} size="sm" />
                            <span className="font-semibold">{kindLook(kind).label}</span>
                            {!account && (
                                <button
                                    type="button"
                                    onClick={() => setStep('kind')}
                                    className="ml-auto text-[13px] font-semibold text-muted-foreground hover:text-foreground"
                                >
                                    Change
                                </button>
                            )}
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="account-name">Name</Label>
                            <Input
                                id="account-name"
                                autoFocus={!account}
                                maxLength={60}
                                value={form.name}
                                placeholder={PLACEHOLDERS[kind]}
                                aria-invalid={Boolean(errors.name)}
                                onChange={(event) => set('name', event.target.value)}
                            />
                            {fieldError('name')}
                        </div>

                        {hasNumbers(kind) && (
                            <div className="grid gap-2">
                                <Label htmlFor="account-numbers">Card and account numbers in SMS</Label>
                                <div
                                    onClick={() => numbersInput.current?.focus()}
                                    className={cn(
                                        'flex min-h-10 cursor-text flex-wrap items-center gap-1.5 rounded-xl border border-input bg-card px-2 py-1.5 transition-[color,box-shadow] focus-within:border-ring focus-within:ring-[3px] focus-within:ring-ring/50',
                                        numbersProblem && 'border-destructive',
                                    )}
                                >
                                    {form.numbers.map((number) => (
                                        <span
                                            key={number}
                                            className="inline-flex h-7 items-center gap-1 rounded-full bg-secondary pr-1 pl-2.5 text-[13px] font-semibold font-rounded tabular"
                                        >
                                            {number}
                                            <button
                                                type="button"
                                                onClick={(event) => {
                                                    event.stopPropagation();
                                                    removeNumber(number);
                                                }}
                                                className="grid size-5 place-items-center rounded-full text-muted-foreground hover:bg-card hover:text-foreground"
                                                aria-label={`Remove ${number}`}
                                            >
                                                <XIcon size={11} weight="bold" aria-hidden="true" />
                                            </button>
                                        </span>
                                    ))}
                                    <input
                                        ref={numbersInput}
                                        id="account-numbers"
                                        inputMode="numeric"
                                        autoComplete="off"
                                        value={form.pending}
                                        placeholder={form.numbers.length ? '' : 'e.g. 5678'}
                                        aria-invalid={Boolean(numbersProblem)}
                                        aria-describedby="account-numbers-help"
                                        onChange={(event) => typeNumber(event.target.value)}
                                        onKeyDown={onNumberKey}
                                        onBlur={() => commitPending()}
                                        className="h-7 min-w-[7ch] flex-1 bg-transparent px-1 text-base outline-none font-rounded tabular placeholder:font-sans placeholder:text-muted-foreground md:text-sm"
                                    />
                                </div>
                                <p
                                    id="account-numbers-help"
                                    className={cn('text-[12.5px]', numbersProblem ? 'text-destructive' : 'text-muted-foreground')}
                                >
                                    {numbersProblem ?? 'The last digits your bank writes in its SMS. Each SMS with one of them lands here.'}
                                </p>
                            </div>
                        )}

                        {!account && (
                            <div className="grid gap-2">
                                <div className="flex items-center justify-between gap-3">
                                    <Label htmlFor="account-on">{word} on</Label>
                                    <Input
                                        id="account-on"
                                        type="date"
                                        value={form.on}
                                        max={today()}
                                        onChange={(event) => set('on', event.target.value)}
                                        className="h-8 w-auto rounded-lg px-2 text-[13px] md:text-[13px]"
                                    />
                                </div>
                                <div className="relative">
                                    <span className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-[13px] font-semibold text-muted-foreground">
                                        {currency}
                                    </span>
                                    <Input
                                        id="account-balance"
                                        type="number"
                                        inputMode="decimal"
                                        step="any"
                                        aria-label={currency ? `${word} (${currency})` : word}
                                        value={form.balance}
                                        placeholder="0.00"
                                        aria-invalid={Boolean(errors.balance)}
                                        onChange={(event) => set('balance', event.target.value)}
                                        className={cn('font-rounded tabular', currency && 'pl-12')}
                                    />
                                </div>
                                {fieldError('balance') ?? fieldError('on') ?? (
                                    <p className="text-[12.5px] text-muted-foreground">
                                        As {word === 'Value' ? 'you know it' : 'the bank shows it'}. Leave it empty to start from 0.
                                    </p>
                                )}
                            </div>
                        )}

                        {kind === 'credit_card' && (
                            <div className="grid gap-2">
                                <Label htmlFor="account-limit">Credit limit</Label>
                                <Input
                                    id="account-limit"
                                    type="number"
                                    inputMode="decimal"
                                    min={0}
                                    step="any"
                                    value={form.creditLimit}
                                    aria-invalid={Boolean(errors.credit_limit)}
                                    onChange={(event) => set('creditLimit', event.target.value)}
                                    className="font-rounded tabular"
                                />
                                {fieldError('credit_limit')}
                            </div>
                        )}

                        {hasDueDay(kind) && (
                            <div className="grid grid-cols-2 gap-3">
                                {kind === 'credit_card' && (
                                    <DayField
                                        id="account-statement"
                                        label="Statement day"
                                        value={form.statementDay}
                                        onChange={(value) => set('statementDay', value)}
                                        error={fieldError('statement_day')}
                                    />
                                )}
                                <DayField
                                    id="account-due"
                                    label="Due day"
                                    value={form.dueDay}
                                    onChange={(value) => set('dueDay', value)}
                                    error={fieldError('due_day')}
                                />
                            </div>
                        )}

                        <Collapsible open={more} onOpenChange={setMore}>
                            <CollapsibleTrigger className="inline-flex items-center gap-1 rounded text-[13px] font-semibold text-muted-foreground hover:text-foreground">
                                More
                                <CaretDownIcon
                                    size={12}
                                    weight="bold"
                                    aria-hidden="true"
                                    className={cn(
                                        'transition-transform duration-200 ease-out-quint motion-reduce:transition-none',
                                        more && 'rotate-180',
                                    )}
                                />
                            </CollapsibleTrigger>
                            <CollapsibleContent className="grid gap-4 pt-3">
                                <div className="grid gap-2">
                                    <Label htmlFor="account-currency">Currency</Label>
                                    <Select
                                        value={form.currency}
                                        disabled={currencyLocked}
                                        onValueChange={(value) => {
                                            set('currency', value);
                                            setErrors((current) => Object.fromEntries(Object.entries(current).filter(([key]) => key !== 'currency')));
                                        }}
                                    >
                                        <SelectTrigger
                                            id="account-currency"
                                            className="h-10 w-full"
                                            aria-invalid={Boolean(errors.currency)}
                                            aria-describedby={currencyLocked ? 'account-currency-hint' : undefined}
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {currencyChoices.map((code) => (
                                                <SelectItem key={code} value={code}>
                                                    <span className="flex min-w-0 items-center gap-2">
                                                        <span className="font-semibold">{code}</span>
                                                        {currencyName(code) && (
                                                            <span className="truncate text-muted-foreground">{currencyName(code)}</span>
                                                        )}
                                                    </span>
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    {fieldError('currency') ??
                                        (currencyLocked && (
                                            <p id="account-currency-hint" className="text-[12.5px] text-muted-foreground">
                                                Can’t change once it has transactions
                                            </p>
                                        ))}
                                </div>
                                <div className="flex items-center justify-between gap-4">
                                    <div className="grid gap-0.5">
                                        <span id="account-exclude" className="text-sm font-medium">
                                            Leave out of net worth
                                        </span>
                                        <span id="account-exclude-hint" className="text-[12.5px] text-muted-foreground">
                                            It stays listed with its balance.
                                        </span>
                                    </div>
                                    <Switch
                                        checked={form.exclude}
                                        onChange={(value) => set('exclude', value)}
                                        labelledBy="account-exclude"
                                        describedBy="account-exclude-hint"
                                    />
                                </div>
                            </CollapsibleContent>
                        </Collapsible>

                        {error && <p className="text-sm text-destructive">{error}</p>}

                        <div className="mt-auto flex justify-end gap-2 pt-2">
                            <Button type="button" variant="ghost" onClick={close}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={!valid || saving}>
                                {saving ? 'Saving…' : account ? 'Save' : 'Add account'}
                            </Button>
                        </div>
                    </form>
                )}

                {step === 'past' && saved && past && (
                    <div className="flex flex-1 flex-col gap-5 p-5 pt-[18px]">
                        <div className="grid gap-1 pr-10">
                            <SheetTitle className="text-xl font-bold tracking-[-0.02em]">Earlier transactions</SheetTitle>
                        </div>
                        <div className="rise grid gap-2">
                            <SheetDescription className="text-[15px] text-foreground">
                                Also put{' '}
                                <b className="font-semibold font-rounded tabular">
                                    {countOf(past.count, 'earlier transaction', 'earlier transactions')}
                                </b>{' '}
                                from these numbers on <b className="font-semibold">{saved.name}</b>?
                            </SheetDescription>
                            {past.elsewhere > 0 && (
                                <p className="text-sm text-muted-foreground">
                                    {past.elsewhere === 1
                                        ? '1 is on another account and stays there.'
                                        : `${amount(past.elsewhere)} are on other accounts and stay there.`}
                                </p>
                            )}
                        </div>

                        {error && <p className="text-sm text-destructive">{error}</p>}

                        <div className="mt-auto flex justify-end gap-2 pt-2">
                            <Button type="button" variant="ghost" onClick={() => onSaved(saved)} disabled={saving}>
                                Not now
                            </Button>
                            <Button type="button" onClick={assign} disabled={saving}>
                                {saving ? 'Moving…' : 'Put them on it'}
                            </Button>
                        </div>
                    </div>
                )}
            </SheetContent>
        </Sheet>
    );
}

// Fields that say their own server errors under them
const SHOWN_BY_FIELDS = ['name', 'numbers', 'balance', 'on', 'credit_limit', 'statement_day', 'due_day', 'currency'];

const withoutNumbers = (errors: Record<string, string[]>) =>
    Object.fromEntries(Object.entries(errors).filter(([key]) => key !== 'numbers' && !key.startsWith('numbers.')));

function DayField({
    id,
    label,
    value,
    onChange,
    error,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    error: React.ReactNode;
}) {
    return (
        <div className="grid content-start gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                type="number"
                inputMode="numeric"
                min={1}
                max={31}
                step={1}
                placeholder="1–31"
                value={value}
                aria-invalid={!isDay(value) || Boolean(error)}
                onChange={(event) => onChange(event.target.value)}
                className="font-rounded tabular"
            />
            {error ?? (!isDay(value) && <p className="text-[12.5px] text-destructive">A day from 1 to 31.</p>)}
        </div>
    );
}

// An on/off switch: ink when on, the track's grey when off
function Switch({
    checked,
    onChange,
    labelledBy,
    describedBy,
}: {
    checked: boolean;
    onChange: (checked: boolean) => void;
    labelledBy: string;
    describedBy?: string;
}) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            aria-labelledby={labelledBy}
            aria-describedby={describedBy}
            onClick={() => onChange(!checked)}
            className={cn(
                'relative inline-flex h-6 w-10 shrink-0 rounded-full transition-colors duration-200 ease-out-quint focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none motion-reduce:transition-none',
                checked ? 'bg-primary' : 'bg-track',
            )}
        >
            <span
                className={cn(
                    'absolute top-0.5 left-0.5 size-5 rounded-full bg-card shadow-card transition-transform duration-200 ease-out-quint motion-reduce:transition-none',
                    checked && 'translate-x-4',
                )}
            />
        </button>
    );
}
