import { useEffect, useState } from 'react';
import { format } from 'date-fns';
import { CheckIcon } from '@phosphor-icons/react';

import KindTile from '@/components/Accounts/KindTile';
import Segmented from '@/components/Domain/Segmented';
import type { NavAccount } from '@/components/Shell/navigation';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { money } from '@/components/Wallet/format';
import { getAllCategories } from '@/Api';
import { createGoal, getGoalBalance, RequestError, updateGoal } from '@/Api/goals';
import { cn } from '@/lib/utils';
import { getAppCurrency } from '@/Utils';
import { type Goal, type GoalAccount, type GoalCategory, tracksAccounts } from '@/Utils/goals';

// Savings and investments first: what most goals count
const GROUPS: { type: string; label: string }[] = [
    { type: 'SAVINGS', label: 'Savings' },
    { type: 'INVESTMENT', label: 'Investment' },
    { type: 'EXPENSES', label: 'Spending' },
    { type: 'INCOME', label: 'Income' },
];

type Track = 'categories' | 'accounts';

const TRACKS: { value: Track; label: string }[] = [
    { value: 'categories', label: 'Categories' },
    { value: 'accounts', label: 'Accounts' },
];

// The owner's own day, which the server's clock may not agree with
const today = () => format(new Date(), 'yyyy-MM-dd');

// A goal keeps what it adds up; a new one starts on accounts once there are some (savings and investments are accounts then)
const trackFor = (goal: Goal | null, accounts: NavAccount[]): Track =>
    goal ? (tracksAccounts(goal) ? 'accounts' : 'categories') : accounts.length > 0 ? 'accounts' : 'categories';

interface GoalFormProps {
    open: boolean;
    // The goal to change; a new one without it
    goal: Goal | null;
    // The open accounts, which a goal can add up instead of categories
    accounts?: NavAccount[];
    onClose: () => void;
    onSaved: (goal: Goal) => void;
}

export default function GoalForm({ open, goal, accounts = [], onClose, onSaved }: GoalFormProps) {
    const [categories, setCategories] = useState<GoalCategory[] | null>(null);
    // A failed load, kept apart from "no categories yet" so the form doesn't claim the owner has none
    const [categoriesError, setCategoriesError] = useState(false);
    const [name, setName] = useState('');
    const [target, setTarget] = useState('');
    const [dueOn, setDueOn] = useState('');
    const [categoryIds, setCategoryIds] = useState<number[]>([]);
    const [track, setTrack] = useState<Track>(() => trackFor(goal, accounts));
    const [accountIds, setAccountIds] = useState<number[]>([]);
    const [balance, setBalance] = useState<number | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!open) return;

        setName(goal?.name ?? '');
        setTarget(goal ? String(goal.amount) : '');
        setDueOn(goal?.due_on ?? '');
        setCategoryIds(goal && !tracksAccounts(goal) ? goal.categories.map((category) => category.id) : []);
        setAccountIds(goal?.accounts?.map((account) => account.id) ?? []);
        setTrack(trackFor(goal, accounts));
        setError(null);
        // The open accounts come with every page; a change to them while the form is open shouldn't reset it
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, goal]);

    useEffect(() => {
        // categoriesError also gates this so a retry (which clears it) is the only way back in, not every render
        if (!open || track !== 'categories' || categories || categoriesError) return;

        getAllCategories()
            .then(({ data }) => setCategories(data.allCategories))
            .catch(() => setCategoriesError(true));
    }, [open, track, categories, categoriesError]);

    // What the picked categories (or accounts) hold now: the goal starts from there
    useEffect(() => {
        const ids = track === 'accounts' ? accountIds : categoryIds;
        setBalance(null);
        if (!open || ids.length === 0) return;

        let cancelled = false;
        getGoalBalance(ids, track)
            .then((total) => !cancelled && setBalance(total))
            .catch(() => !cancelled && setBalance(null));

        return () => {
            cancelled = true;
        };
    }, [open, track, categoryIds, accountIds]);

    // Open accounts, then any closed one the goal already counts, so it can still be taken off
    const accountChoices: GoalAccount[] = [
        ...accounts,
        ...(goal?.accounts ?? []).filter((counted) => !accounts.some((open) => open.id === counted.id)),
    ];
    // Accounts are a choice once there are some, or when the goal counts them already
    const canTrackAccounts = accountChoices.length > 0;
    const onAccounts = track === 'accounts';
    const picked = onAccounts ? accountIds : categoryIds;

    const earliest = goal?.starts_on ?? today();
    const valid = name.trim() !== '' && Number(target) > 0 && dueOn !== '' && dueOn >= earliest && picked.length > 0;

    const toggleCategory = (id: number) =>
        setCategoryIds((ids) => (ids.includes(id) ? ids.filter((selected) => selected !== id) : [...ids, id]));

    const toggleAccount = (id: number) => setAccountIds((ids) => (ids.includes(id) ? ids.filter((selected) => selected !== id) : [...ids, id]));

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        if (!valid || saving) return;

        const input = { name: name.trim(), amount: Number(target), dueOn, ...(onAccounts ? { accountIds } : { categoryIds }) };
        setSaving(true);
        setError(null);
        (goal ? updateGoal(goal.id, input) : createGoal(input, today()))
            .then(onSaved)
            .catch((reason) => {
                const first = reason instanceof RequestError ? Object.values(reason.errors)[0]?.[0] : null;
                setError(first ?? `Couldn't ${goal ? 'save' : 'create'} the goal. Try again.`);
            })
            .finally(() => setSaving(false));
    };

    const currency = getAppCurrency();

    return (
        <Dialog open={open} onOpenChange={(isOpen) => !isOpen && onClose()}>
            <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{goal ? 'Edit goal' : 'New goal'}</DialogTitle>
                    <DialogDescription>
                        A total to reach in some {onAccounts ? 'accounts' : 'categories'} by a day. What's in them already counts.
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="grid gap-5">
                    <div className="grid gap-2">
                        <Label htmlFor="goal-name">Name</Label>
                        <Input id="goal-name" autoFocus value={name} placeholder="e.g. Emergency fund" onChange={(event) => setName(event.target.value)} />
                    </div>

                    <div className="grid grid-cols-2 gap-3">
                        <div className="grid gap-2">
                            <Label htmlFor="goal-amount">{currency ? `Reach (${currency})` : 'Reach'}</Label>
                            <Input
                                id="goal-amount"
                                type="number"
                                inputMode="decimal"
                                min={0}
                                step="any"
                                className="tabular-nums"
                                value={target}
                                onChange={(event) => setTarget(event.target.value)}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="goal-due">By</Label>
                            <Input id="goal-due" type="date" value={dueOn} min={earliest} onChange={(event) => setDueOn(event.target.value)} />
                        </div>
                    </div>

                    <fieldset className="grid gap-3">
                        <legend className="mb-2 text-sm font-medium">{canTrackAccounts ? 'Track' : 'What counts'}</legend>
                        {canTrackAccounts && <Segmented label="Track" options={TRACKS} value={track} onChange={setTrack} />}
                        {onAccounts && (
                            <div className="grid gap-x-3 sm:grid-cols-2">
                                {accountChoices.map((account) => {
                                    const selected = accountIds.includes(account.id);

                                    return (
                                        <button
                                            key={account.id}
                                            type="button"
                                            role="checkbox"
                                            aria-checked={selected}
                                            onClick={() => toggleAccount(account.id)}
                                            className="-mx-2 grid grid-cols-[28px_minmax(0,1fr)_auto] items-center gap-x-2.5 rounded-xl px-2 py-2 text-left text-sm transition-colors duration-150 hover:bg-secondary/60 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                                        >
                                            {/* The name says it; the kind's label would only be read before it */}
                                            <span aria-hidden="true" className="contents">
                                                <KindTile kind={account.kind} size="sm" />
                                            </span>
                                            <span className="truncate font-medium">{account.name}</span>
                                            <span
                                                aria-hidden="true"
                                                className={cn(
                                                    'grid size-5 place-items-center rounded-md transition-colors duration-150',
                                                    selected
                                                        ? 'bg-primary text-primary-foreground'
                                                        : 'ring-[1.5px] ring-muted-foreground/35 ring-inset',
                                                )}
                                            >
                                                {selected && <CheckIcon size={13} weight="bold" />}
                                            </span>
                                        </button>
                                    );
                                })}
                            </div>
                        )}
                        {!onAccounts && categories === null && !categoriesError && <p className="text-sm text-muted-foreground">Loading…</p>}
                        {!onAccounts && categoriesError && (
                            <div className="flex items-center gap-2 text-sm text-muted-foreground">
                                <span>Couldn't load your categories.</span>
                                <Button type="button" variant="outline" size="sm" onClick={() => setCategoriesError(false)}>
                                    Try again
                                </Button>
                            </div>
                        )}
                        {/* Only once a load actually came back empty, never for a load that failed */}
                        {!onAccounts && categories?.length === 0 && <p className="text-sm text-muted-foreground">Add a category first.</p>}
                        {!onAccounts &&
                            categories &&
                            GROUPS.map(({ type, label }) => {
                                const group = categories.filter((category) => category.type === type);
                                if (group.length === 0) return null;

                                return (
                                    <div key={type} className="grid gap-1.5">
                                        <span className="text-xs font-semibold text-muted-foreground">{label}</span>
                                        <div className="flex flex-wrap gap-2">
                                            {group.map((category) => {
                                                const selected = categoryIds.includes(category.id);

                                                return (
                                                    <button
                                                        key={category.id}
                                                        type="button"
                                                        aria-pressed={selected}
                                                        onClick={() => toggleCategory(category.id)}
                                                        className={`inline-flex h-8 items-center gap-1.5 rounded-full border px-3 text-sm transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none ${
                                                            selected ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-muted'
                                                        }`}
                                                    >
                                                        {selected && <CheckIcon size={14} weight="bold" aria-hidden="true" />}
                                                        {category.name}
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    </div>
                                );
                            })}
                        {picked.length > 0 && balance !== null && (
                            <p className="text-sm text-muted-foreground">
                                {/* Debts count below zero: a loan's goal starts from what's owed */}
                                {picked.length === 1 ? (balance < 0 ? 'It owes' : 'It holds') : balance < 0 ? 'They owe' : 'They hold'}{' '}
                                <b className="font-semibold text-foreground font-rounded tabular">{money(Math.abs(balance))}</b> now.
                            </p>
                        )}
                    </fieldset>

                    {error && <p className="text-sm text-destructive">{error}</p>}

                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={!valid || saving}>
                            {saving ? 'Saving…' : goal ? 'Save goal' : 'Create goal'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
