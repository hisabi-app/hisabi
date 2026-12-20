import { useEffect, useState } from 'react';
import { format } from 'date-fns';
import { CheckIcon } from '@phosphor-icons/react';

import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { money } from '@/components/Wallet/format';
import { getAllCategories } from '@/Api';
import { createGoal, getGoalBalance, RequestError, updateGoal } from '@/Api/goals';
import { getAppCurrency } from '@/Utils';
import type { Goal, GoalCategory } from '@/Utils/goals';

// Savings and investments first: what most goals count
const GROUPS: { type: string; label: string }[] = [
    { type: 'SAVINGS', label: 'Savings' },
    { type: 'INVESTMENT', label: 'Investment' },
    { type: 'EXPENSES', label: 'Spending' },
    { type: 'INCOME', label: 'Income' },
];

// The owner's own day, which the server's clock may not agree with
const today = () => format(new Date(), 'yyyy-MM-dd');

interface GoalFormProps {
    open: boolean;
    // The goal to change; a new one without it
    goal: Goal | null;
    onClose: () => void;
    onSaved: (goal: Goal) => void;
}

export default function GoalForm({ open, goal, onClose, onSaved }: GoalFormProps) {
    const [categories, setCategories] = useState<GoalCategory[] | null>(null);
    // A failed load, kept apart from "no categories yet" so the form doesn't claim the owner has none
    const [categoriesError, setCategoriesError] = useState(false);
    const [name, setName] = useState('');
    const [target, setTarget] = useState('');
    const [dueOn, setDueOn] = useState('');
    const [categoryIds, setCategoryIds] = useState<number[]>([]);
    const [balance, setBalance] = useState<number | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!open) return;

        setName(goal?.name ?? '');
        setTarget(goal ? String(goal.amount) : '');
        setDueOn(goal?.due_on ?? '');
        setCategoryIds(goal?.categories.map((category) => category.id) ?? []);
        setError(null);
    }, [open, goal]);

    useEffect(() => {
        // categoriesError also gates this so a retry (which clears it) is the only way back in, not every render
        if (!open || categories || categoriesError) return;

        getAllCategories()
            .then(({ data }) => setCategories(data.allCategories))
            .catch(() => setCategoriesError(true));
    }, [open, categories, categoriesError]);

    // What the picked categories hold now: the goal starts from there
    useEffect(() => {
        setBalance(null);
        if (!open || categoryIds.length === 0) return;

        let cancelled = false;
        getGoalBalance(categoryIds)
            .then((total) => !cancelled && setBalance(total))
            .catch(() => !cancelled && setBalance(null));

        return () => {
            cancelled = true;
        };
    }, [open, categoryIds]);

    const earliest = goal?.starts_on ?? today();
    const valid = name.trim() !== '' && Number(target) > 0 && dueOn !== '' && dueOn >= earliest && categoryIds.length > 0;

    const toggleCategory = (id: number) =>
        setCategoryIds((ids) => (ids.includes(id) ? ids.filter((selected) => selected !== id) : [...ids, id]));

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        if (!valid || saving) return;

        const input = { name: name.trim(), amount: Number(target), dueOn, categoryIds };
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
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{goal ? 'Edit goal' : 'New goal'}</DialogTitle>
                    <DialogDescription>A total to reach in some categories by a day. What's in them already counts.</DialogDescription>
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
                        <legend className="mb-2 text-sm font-medium">What counts</legend>
                        {categories === null && !categoriesError && <p className="text-sm text-muted-foreground">Loading…</p>}
                        {categoriesError && (
                            <div className="flex items-center gap-2 text-sm text-muted-foreground">
                                <span>Couldn't load your categories.</span>
                                <Button type="button" variant="outline" size="sm" onClick={() => setCategoriesError(false)}>
                                    Try again
                                </Button>
                            </div>
                        )}
                        {/* Only once a load actually came back empty, never for a load that failed */}
                        {categories?.length === 0 && <p className="text-sm text-muted-foreground">Add a category first.</p>}
                        {categories &&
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
                        {categoryIds.length > 0 && balance !== null && (
                            <p className="text-sm text-muted-foreground">
                                {categoryIds.length === 1 ? 'It holds' : 'They hold'} <b className="font-semibold text-foreground font-rounded tabular">{money(balance)}</b> now.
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
