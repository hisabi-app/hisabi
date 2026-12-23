import { useCallback, useEffect, useState } from 'react';
import { Head } from '@inertiajs/react';
import { FlagIcon, PlusIcon, WalletIcon } from '@phosphor-icons/react';

import Authenticated from '@/Layouts/Authenticated';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import Budgets from '@/components/Domain/Budgets';
import DetailSheet from '@/components/Home/DetailSheet';
import type { Detail } from '@/components/Home/types';
import { HistoryRangePicker } from '@/components/Domain/BudgetHistory';
import { useBudgetsHistory } from '@/hooks/useBudgetsHistory';
import { useDataChanged } from '@/hooks/useDataChanged';
import GoalsPanel from '@/components/Goals/GoalsPanel';
import GoalForm from '@/components/Goals/GoalForm';
import { useOpenAccounts } from '@/components/Accounts/useOpenAccounts';
import type { Goal } from '@/Utils/goals';
import { getGoals } from '@/Api/goals';
import Create from './Create';
import PageHeader from '@/components/Wallet/PageHeader';
import { markSeen } from '@/components/Shell/navigation';

type View = 'now' | 'history';

const VIEWS: { value: View; label: string }[] = [
    { value: 'now', label: 'Now' },
    { value: 'history', label: 'History' },
];

export default function Index({ auth, hasHistory }: { auth: any; hasHistory: boolean }) {
    const [view, setView] = useState<View>('now');
    const history = useBudgetsHistory();
    const [refreshKey, setRefreshKey] = useState(0);
    // /budgets?create=1&category=3&name=Groceries opens the form prefilled (from the home's suggestion)
    const [prefill, setPrefill] = useState(() => {
        const params = new URLSearchParams(window.location.search);
        const category = Number(params.get('category'));

        return params.get('create') ? { name: params.get('name') ?? '', categoryIds: category ? [category] : [] } : null;
    });
    const [showCreate, setShowCreate] = useState(prefill !== null);
    const [goals, setGoals] = useState<Goal[]>([]);
    // A failed load or refresh; the last goals stay on screen, so only this line says it
    const [goalsError, setGoalsError] = useState(false);
    // The goal form: open for a new goal (null) or to change one
    const [goalForm, setGoalForm] = useState<{ goal: Goal | null } | null>(null);
    // A goal can add up accounts instead of categories
    const { accounts } = useOpenAccounts();
    // A budget's transactions this period, the same sheet the home opens
    const [detail, setDetail] = useState<Detail>(null);

    const loadGoals = useCallback(() => {
        getGoals()
            .then((loaded) => {
                setGoals(loaded);
                setGoalsError(false);
            })
            .catch(() => setGoalsError(true));
    }, []);

    useEffect(() => markSeen('budgets'), []);
    useEffect(loadGoals, [loadGoals]);

    const refresh = () => {
        history.reload();
        setRefreshKey((key) => key + 1);
    };

    // A new or changed transaction can move a budget or a goal
    useDataChanged(() => {
        refresh();
        loadGoals();
    });

    const closeCreate = () => {
        setShowCreate(false);
        if (!prefill) return;

        window.history.replaceState({}, '', window.location.pathname);
        setPrefill(null);
    };

    const onCreated = () => {
        closeCreate();
        refresh();
    };

    const selectView = (value: View) => {
        setView(value);
        if (value === 'history') history.load();
    };

    const actions = (
        <>
            {view === 'history' && history.state.data && <HistoryRangePicker meta={history.state.data.meta} onChange={history.load} />}
            {hasHistory && (
                <div
                    role="group"
                    aria-label="Budgets view"
                    className="inline-flex h-9 items-center rounded-full bg-card p-[3px] shadow-card ring-1 ring-border ring-inset"
                >
                    {VIEWS.map(({ value, label }) => (
                        <button
                            key={value}
                            type="button"
                            aria-pressed={view === value}
                            onClick={() => selectView(value)}
                            className={`h-full rounded-full px-3.5 text-[13px] font-semibold transition-colors duration-200 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none ${
                                view === value ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            {label}
                        </button>
                    ))}
                </div>
            )}
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button aria-label="New budget or goal">
                        <PlusIcon weight="bold" aria-hidden="true" />
                        <span className="hidden sm:inline">New</span>
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuItem onSelect={() => setShowCreate(true)}>
                        <WalletIcon aria-hidden="true" />
                        Budget
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => setGoalForm({ goal: null })}>
                        <FlagIcon aria-hidden="true" />
                        Goal
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </>
    );

    return (
        <Authenticated auth={auth}>
            <Head title="Budgets" />

            <Create open={showCreate} onClose={closeCreate} onCreated={onCreated} initial={prefill} />
            <DetailSheet
                detail={detail}
                brands={[]}
                onClose={() => {
                    setDetail(null);
                    refresh();
                }}
            />
            <GoalForm
                open={goalForm !== null}
                goal={goalForm?.goal ?? null}
                accounts={accounts}
                onClose={() => setGoalForm(null)}
                onSaved={() => {
                    setGoalForm(null);
                    loadGoals();
                }}
            />

            <div className="mx-auto grid w-full max-w-[1100px] gap-3.5 px-4 pt-6 md:px-6 md:pt-7">
                <PageHeader title="Budgets" actions={actions} />
                <Budgets
                    view={view}
                    history={history.state}
                    onChange={refresh}
                    refreshKey={refreshKey}
                    hideEmpty={goals.length > 0}
                    onOpen={(id) => setDetail({ kind: 'budget', id })}
                />
                {view === 'now' && (
                    <GoalsPanel goals={goals} error={goalsError} onRetry={loadGoals} onEdit={(goal) => setGoalForm({ goal })} onChange={loadGoals} />
                )}
            </div>
        </Authenticated>
    );
}
