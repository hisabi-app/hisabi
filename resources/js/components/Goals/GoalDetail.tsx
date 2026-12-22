import { useEffect, useState } from 'react';
import { Link } from '@inertiajs/react';
import { format, parseISO } from 'date-fns';

import { Button } from '@/components/ui/button';
import { SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import CountUp from '@/components/Wallet/CountUp';
import Tile from '@/components/Wallet/Tile';
import { amount, toAmount } from '@/components/Wallet/format';
import TransactionRow from '@/components/Home/TransactionRow';
import { getGoalDetail } from '@/Api/goals';
import { getAppCurrency } from '@/Utils';
import GoalChart from './GoalChart';
import { type Goal, type GoalDetail as Detail, goalSources, goalStatusClass, goalStatusText, tracksAccounts } from '@/Utils/goals';

// "Nothing on this account since the goal started."
const nothingSince = (goal: Goal): string => {
    if (tracksAccounts(goal)) return `Nothing on ${goal.accounts?.length === 1 ? 'this account' : 'these accounts'} since the goal started.`;

    return `Nothing in ${goal.categories.length === 1 ? 'this category' : 'these categories'} since the goal started.`;
};

// A goal in full: what its categories (or accounts) hold against its amount, the line they've climbed, and what counted since it started
// Without onEdit (opened from the home) it links to the Budgets page, where goals are changed
export default function GoalDetail({ id, onEdit }: { id: number; onEdit?: (goal: Goal) => void }) {
    const [data, setData] = useState<Detail | null>(null);
    const [error, setError] = useState(false);

    useEffect(() => {
        let cancelled = false;
        setData(null);
        setError(false);
        getGoalDetail(id)
            .then((detail) => !cancelled && setData(detail))
            .catch(() => !cancelled && setError(true));

        return () => {
            cancelled = true;
        };
    }, [id]);

    if (error) {
        return (
            <div className="p-5">
                <SheetTitle className="text-xl font-bold">Goal</SheetTitle>
                <p className="mt-3 text-muted-foreground">Couldn’t load this goal. Close it and try again.</p>
            </div>
        );
    }

    if (!data) {
        return (
            <div className="grid gap-5 p-5" aria-busy="true">
                <SheetTitle className="sr-only">Loading goal</SheetTitle>
                <Skeleton className="h-9 w-40" />
                <Skeleton className="h-16 w-full" />
                <Skeleton className="h-28 w-full" />
                <Skeleton className="h-40 w-full" />
            </div>
        );
    }

    const { goal, running, transactions } = data;

    return (
        <div className="grid gap-6 p-5 pt-[18px]">
            <SheetTitle className="flex items-center gap-2.5 pr-10 text-xl font-bold tracking-[-0.02em]">
                {/* A goal over accounts has no category look: the wallet on grey, as in the goals list */}
                <Tile color={goal.color} icon={goal.icon ?? 'wallet'} />
                {goal.name}
            </SheetTitle>

            <div className="rise">
                <p className="font-medium text-muted-foreground">
                    {goalSources(goal)} · by {format(parseISO(goal.due_on), 'd MMM yyyy')}
                </p>
                <p className="mt-0.5 text-[34px] leading-[1.1] font-bold tracking-[-0.03em] font-rounded">
                    <CountUp value={toAmount(goal.progress)} format={(value) => amount(value)} />
                    <small className="ml-1.5 text-[0.45em] font-semibold tracking-normal text-muted-foreground">
                        of {getAppCurrency()} {amount(goal.amount)}
                    </small>
                </p>
                <p className={`mt-0.5 text-sm ${goalStatusClass(goal.status)}`}>{goalStatusText(goal)}</p>
            </div>

            <section className="rise" style={{ '--i': 1 } as React.CSSProperties}>
                <GoalChart goal={goal} running={running} />
            </section>

            <section className="rise" style={{ '--i': 2 } as React.CSSProperties}>
                <h3 className="mb-1 text-[13px] font-bold">Since {format(parseISO(goal.starts_on), 'd MMM yyyy')}</h3>
                {transactions.length === 0 ? (
                    <p className="py-2 text-muted-foreground">{nothingSince(goal)}</p>
                ) : (
                    <div className="divide-y">
                        {transactions.map((transaction) => (
                            <TransactionRow key={transaction.id} transaction={transaction} />
                        ))}
                    </div>
                )}
            </section>

            <div>
                {onEdit ? (
                    <Button variant="secondary" onClick={() => onEdit(goal)}>
                        Edit goal
                    </Button>
                ) : (
                    <Link href="/budgets" className="text-[13px] font-semibold text-info hover:underline">
                        See it with your budgets
                    </Link>
                )}
            </div>
        </div>
    );
}
