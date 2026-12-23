import { useEffect, useState } from 'react';
import { DotsThreeIcon, PencilSimpleIcon, TrashIcon } from '@phosphor-icons/react';

import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Sheet, SheetContent } from '@/components/ui/sheet';
import Tile from '@/components/Wallet/Tile';
import { categoryColor } from '@/components/Wallet/categoryColor';
import { amount } from '@/components/Wallet/format';
import { deleteGoal } from '@/Api/goals';
import GoalDetail from './GoalDetail';
import { type Goal, dueLabel, goalPercentage, goalStatusClass, goalStatusText, pacePercentage, tracksAccounts } from '@/Utils/goals';

interface GoalsProps {
    goals: Goal[];
    onEdit: (goal: Goal) => void;
    // Called after a goal is deleted
    onChange: () => void;
}

// The goals under the budgets: each row reads like a budget's, the bar being what's there and the tick where a steady pace would be
export default function Goals({ goals, onEdit, onChange }: GoalsProps) {
    const [open, setOpen] = useState<number | null>(null);
    // Keep the detail on screen while the sheet slides out
    const [shown, setShown] = useState<number | null>(null);
    const [deleting, setDeleting] = useState<Goal | null>(null);

    useEffect(() => {
        if (open !== null) setShown(open);
    }, [open]);

    if (goals.length === 0) return null;

    return (
        <section className="grid gap-3">
            <h2 className="px-1 text-[15px] font-bold">
                Goals <span className="font-normal text-muted-foreground">· {goals.length}</span>
            </h2>
            <Card className="rise gap-0 overflow-hidden py-0">
                {goals.map((goal, index) => (
                    <GoalRow
                        key={goal.id}
                        goal={goal}
                        className={index > 0 ? 'border-t' : ''}
                        onOpen={() => setOpen(goal.id)}
                        onEdit={() => onEdit(goal)}
                        onDelete={() => setDeleting(goal)}
                    />
                ))}
            </Card>

            <Sheet open={open !== null} onOpenChange={(isOpen) => !isOpen && setOpen(null)}>
                <SheetContent side="right" aria-describedby={undefined} className="gap-0 overflow-y-auto p-0 sm:max-w-[400px]">
                    {shown !== null && (
                        <GoalDetail
                            id={shown}
                            onEdit={(goal) => {
                                setOpen(null);
                                onEdit(goal);
                            }}
                        />
                    )}
                </SheetContent>
            </Sheet>

            <DeleteGoalDialog
                goal={deleting}
                onClose={() => setDeleting(null)}
                onDeleted={() => {
                    setDeleting(null);
                    onChange();
                }}
            />
        </section>
    );
}

interface GoalRowProps {
    goal: Goal;
    className?: string;
    onOpen: () => void;
    onEdit: () => void;
    onDelete: () => void;
}

function GoalRow({ goal, className = '', onOpen, onEdit, onDelete }: GoalRowProps) {
    const color = categoryColor(goal.color);
    // Past its last day, or reached, there's no pace left to keep
    const showPace = goal.status === 'on_track' || goal.status === 'behind';

    return (
        <div
            className={`relative grid grid-cols-[minmax(0,1fr)_auto_auto] items-center gap-x-6 gap-y-3 py-4 pr-3 pl-5 transition-colors duration-150 hover:bg-secondary/60 md:grid-cols-[220px_minmax(0,1fr)_150px_auto] md:gap-x-8 ${className}`}
        >
            <span className="flex items-center gap-3">
                <Tile color={goal.color} icon={goal.icon ?? 'wallet'} />
                <span className="grid min-w-0 gap-0.5">
                    {/* The whole row (bar included) opens the goal; the menu and the pace tick sit above it */}
                    <button
                        type="button"
                        onClick={onOpen}
                        className="truncate text-left font-semibold after:absolute after:inset-0 after:z-[1] focus-visible:outline-none focus-visible:after:ring-[3px] focus-visible:after:ring-ring/50 focus-visible:after:ring-inset"
                    >
                        {goal.name}
                    </button>
                    <span className="text-xs">
                        <span className={goalStatusClass(goal.status)}>{goalStatusText(goal)}</span>
                        <span className="text-muted-foreground"> · {dueLabel(goal.due_on)}</span>
                    </span>
                </span>
            </span>

            <span className="relative order-last col-span-3 h-2 rounded-full bg-track md:order-none md:col-span-1" aria-hidden="true">
                <span className="grow-x absolute inset-y-0 left-0 rounded-full" style={{ width: `${goalPercentage(goal)}%`, background: color }} />
                {showPace && (
                    <span
                        className="absolute -top-1 z-[2] h-4 w-0.5 -translate-x-1/2 rounded-full bg-foreground"
                        style={{ left: `${pacePercentage(goal)}%` }}
                        title="Where a steady pace would be today"
                    />
                )}
            </span>

            <span className="grid gap-0.5 text-right">
                <span className="font-semibold font-rounded tabular-nums">{amount(goal.progress)}</span>
                <span className="text-xs text-muted-foreground tabular-nums">of {amount(goal.amount)}</span>
            </span>

            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        variant="ghost"
                        size="icon"
                        className="relative z-10 -ml-3 size-8 text-muted-foreground md:-ml-5"
                        aria-label={`More actions for ${goal.name}`}
                    >
                        <DotsThreeIcon size={18} weight="bold" aria-hidden="true" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuItem onSelect={onEdit}>
                        <PencilSimpleIcon aria-hidden="true" />
                        Edit
                    </DropdownMenuItem>
                    <DropdownMenuItem variant="destructive" onSelect={onDelete}>
                        <TrashIcon aria-hidden="true" />
                        Delete
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    );
}

function DeleteGoalDialog({ goal, onClose, onDeleted }: { goal: Goal | null; onClose: () => void; onDeleted: () => void }) {
    const [deleting, setDeleting] = useState(false);
    const [error, setError] = useState(false);
    // Keeps the name on screen while the dialog fades out
    const [shown, setShown] = useState<Goal | null>(null);

    useEffect(() => {
        if (!goal) return;

        setShown(goal);
        setError(false);
    }, [goal]);

    const confirm = () => {
        if (!goal) return;

        setDeleting(true);
        setError(false);
        deleteGoal(goal.id)
            .then(onDeleted)
            .catch(() => setError(true))
            .finally(() => setDeleting(false));
    };

    return (
        <Dialog open={goal !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Delete {shown?.name}?</DialogTitle>
                    <DialogDescription>
                        Your {shown && tracksAccounts(shown) ? 'accounts' : 'categories'} and transactions stay as they are.
                    </DialogDescription>
                </DialogHeader>

                {error && <p className="text-sm text-destructive">Couldn't delete the goal. Try again.</p>}

                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button variant="destructive" onClick={confirm} disabled={deleting}>
                        {deleting ? 'Deleting…' : 'Delete goal'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
