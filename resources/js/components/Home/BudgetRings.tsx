import Panel from '@/components/Wallet/Panel';
import Ring from '@/components/Wallet/Ring';
import { categoryColor } from '@/components/Wallet/categoryColor';
import { amount, toAmount } from '@/components/Wallet/format';
import { getCategoryIcon } from '@/Utils/categoryIcons';
import { type Goal, goalPercentage, goalStatusClass, goalStatusText } from '@/Utils/goals';
import type { Budget } from './types';

export function budgetStatusLine(status: Budget['status'], spent: number, total: number) {
    switch (status) {
        case 'over':
            return <span className="font-semibold text-destructive">Over by {amount(spent - total)}</span>;
        case 'ahead':
            return <span className="font-semibold text-warning">Ahead of pace</span>;
        case 'used':
            return <span className="text-muted-foreground">Fully used</span>;
        default:
            return <span className="text-muted-foreground">{amount(total - spent)} left</span>;
    }
}

interface BudgetRingsProps {
    budgets: Budget[];
    goals?: Goal[];
    index: number;
    onOpen: (id: number) => void;
    onOpenGoal?: (id: number) => void;
}

// Budgets, then goals, as rings: eight at most
export default function BudgetRings({ budgets, goals = [], index, onOpen, onOpenGoal }: BudgetRingsProps) {
    const shown = budgets.slice(0, 8);
    const shownGoals = goals.slice(0, 8 - shown.length);
    const title = shown.length === 0 ? 'Goals' : shownGoals.length > 0 ? 'Budgets and goals' : 'Budgets';

    return (
        <Panel title={title} more={{ label: 'All', href: '/budgets' }} index={index}>
            <div className="mt-2 grid grid-cols-2 gap-x-2 gap-y-3 sm:grid-cols-4">
                {shown.map((budget, i) => {
                    const spent = toAmount(budget.total_transactions_amount);
                    const total = toAmount(budget.amount);
                    const color = categoryColor(budget.color);
                    const Icon = getCategoryIcon(budget.icon ?? '');

                    return (
                        <button
                            key={budget.id}
                            type="button"
                            onClick={() => onOpen(budget.id)}
                            className="grid justify-items-center gap-px rounded-2xl px-1 py-1.5 text-center transition-colors duration-150 hover:bg-secondary"
                        >
                            <Ring value={total > 0 ? (spent / total) * 100 : 0} color={color} index={i} className="mb-1.5">
                                <Icon size={20} weight="bold" style={{ color }} aria-hidden="true" />
                            </Ring>
                            <span className="max-w-full truncate text-[13px] font-semibold">{budget.name}</span>
                            <span className="text-xs text-muted-foreground font-rounded tabular">
                                {amount(spent)} / {amount(total)}
                            </span>
                            <span className="text-[11.5px]">{budgetStatusLine(budget.status, spent, total)}</span>
                        </button>
                    );
                })}
                {shownGoals.map((goal, i) => {
                    const color = categoryColor(goal.color);
                    const Icon = getCategoryIcon(goal.icon ?? '');

                    return (
                        <button
                            key={`goal-${goal.id}`}
                            type="button"
                            onClick={() => onOpenGoal?.(goal.id)}
                            className="grid justify-items-center gap-px rounded-2xl px-1 py-1.5 text-center transition-colors duration-150 hover:bg-secondary"
                        >
                            <Ring value={goalPercentage(goal)} color={color} index={shown.length + i} className="mb-1.5">
                                <Icon size={20} weight="bold" style={{ color }} aria-hidden="true" />
                            </Ring>
                            <span className="max-w-full truncate text-[13px] font-semibold">{goal.name}</span>
                            <span className="text-xs text-muted-foreground font-rounded tabular">
                                {amount(goal.progress)} / {amount(goal.amount)}
                            </span>
                            <span className={`text-[11.5px] ${goalStatusClass(goal.status)}`}>{goalStatusText(goal)}</span>
                        </button>
                    );
                })}
            </div>
        </Panel>
    );
}
