import { useCallback, useEffect, useMemo, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { ChatCircleTextIcon, ReceiptIcon } from '@phosphor-icons/react';

import Authenticated from '@/Layouts/Authenticated';
import ChooseAccountSheet from '@/components/Accounts/ChooseAccountSheet';
import { checkHref } from '@/components/Accounts/format';
import { accountsChanged } from '@/components/Accounts/refresh';
import { useOpenAccounts } from '@/components/Accounts/useOpenAccounts';
import BudgetRings from '@/components/Home/BudgetRings';
import BudgetSuggestion from '@/components/Home/BudgetSuggestion';
import DetailSheet from '@/components/Home/DetailSheet';
import FirstRun from '@/components/Home/FirstRun';
import HomeSkeleton from '@/components/Home/HomeSkeleton';
import Insights from '@/components/Home/Insights';
import MonthCard from '@/components/Home/MonthCard';
import NeedsYou, { type NeedsYouItem } from '@/components/Home/NeedsYou';
import Recent from '@/components/Home/Recent';
import { dueSoonItems, newNumberItems, noAccountItem, noRateItems, offByItems, RATES_HREF } from '@/components/Home/accountItems';
import { transferSuggestionItems, waitingLegItems } from '@/components/Home/transferItems';
import { monthName } from '@/components/Home/dates';
import type { Detail, HomeData, NewNumber } from '@/components/Home/types';
import TransferSheet from '@/components/Transfers/TransferSheet';
import TransferSuggestions from '@/components/Transfers/TransferSuggestions';
import type { TransferLeg, TransferPair } from '@/components/Transfers/types';
import EmptyState from '@/components/Wallet/EmptyState';
import AddButton from '@/components/Shell/AddButton';
import PageHeader from '@/components/Wallet/PageHeader';
import Tile from '@/components/Wallet/Tile';
import { amount } from '@/components/Wallet/format';
import { Button } from '@/components/ui/button';
import { getHome } from '@/Api/home';
import { requestAdd, useDataChanged } from '@/hooks/useDataChanged';

export default function Home({ auth }: { auth: any }) {
    const [data, setData] = useState<HomeData | null>(null);
    const [error, setError] = useState(false);
    const [detail, setDetail] = useState<Detail>(null);
    // A new card number whose account is being chosen
    const [choosing, setChoosing] = useState<NewNumber | null>(null);
    // A transfer opened from Recent, or a waiting leg from Needs you
    const [leg, setLeg] = useState<TransferLeg | null>(null);
    // The suggested pairs being checked
    const [checking, setChecking] = useState<TransferPair[] | null>(null);
    const { accounts } = useOpenAccounts();

    const load = useCallback(() => {
        getHome()
            .then((home: HomeData) => {
                setData(home);
                setError(false);
            })
            .catch(() => setError(true));
    }, []);

    useEffect(load, [load]);
    useDataChanged(load);

    const closeDetail = () => {
        setDetail(null);
        load();
    };

    const needsYou = useMemo<NeedsYouItem[]>(() => {
        if (!data) return [];

        const {
            brands,
            budgets,
            unparsed_sms: unparsedSms,
            no_brand: noBrand,
            new_numbers: newNumbers,
            no_account: noAccount,
            transfers,
            waiting_legs: waitingLegs,
            due_soon: dueSoon,
            off_by: offBy,
            no_rate: noRate,
        } = data.needs_you;
        const budgetLook = (id: number) => data.budgets.find((budget) => budget.id === id);
        const items: NeedsYouItem[] = [];

        if (brands.count > 0) {
            items.push({
                key: 'brands',
                tile: <Tile />,
                title: brands.count === 1 ? '1 new brand needs a category' : `${brands.count} new brands need a category`,
                detail: brands.items
                    .slice(0, 3)
                    .map((brand) => brand.name)
                    .join(', '),
                action: 'Assign',
                onAction: () => setDetail({ kind: 'brands' }),
            });
        }

        budgets.forEach((budget) => {
            const look = budgetLook(budget.id);
            items.push({
                key: `budget-${budget.id}`,
                tile: <Tile color={look?.color} icon={look?.icon ?? 'Wallet'} />,
                title: budget.status === 'over' ? `${budget.name} is over budget` : `${budget.name} is ahead of pace`,
                detail: `${amount(budget.spent)} of ${amount(budget.amount)}`,
                action: 'Review',
                onAction: () => setDetail({ kind: 'budget', id: budget.id }),
            });
        });

        // A card payment due soon, then an account the bank disagrees with (Review opens its page at that check)
        items.push(...dueSoonItems(dueSoon, (item) => router.visit(`/accounts/${item.account.id}`)));
        items.push(...offByItems(offBy, (item) => router.visit(checkHref(item.account.id, item.check_id))));

        // A currency with no rate at all keeps its accounts out of net worth: type one in Settings
        items.push(...noRateItems(noRate, () => router.visit(RATES_HREF)));

        // A card number SMS name that no account has: which account is it?
        items.push(...newNumberItems(newNumbers, setChoosing));

        // Money that left one account and reached another: link them? And legs still waiting for their other side
        items.push(...transferSuggestionItems(transfers, setChecking));
        items.push(...waitingLegItems(waitingLegs, setLeg));

        if (noBrand > 0) {
            items.push({
                key: 'no-brand',
                tile: (
                    <span className="grid size-9 place-items-center rounded-[10px] bg-secondary text-muted-foreground ring-1 ring-border ring-inset">
                        <ReceiptIcon size={18} weight="bold" aria-hidden="true" />
                    </span>
                ),
                title: noBrand === 1 ? '1 transaction has no brand' : `${noBrand} transactions have no brand`,
                detail: 'Pick a brand so they count in your totals',
                action: 'Review',
                onAction: () => router.visit('/transactions?brand=none'),
            });
        }

        // Only once there are accounts: the server sends 0 before
        items.push(...noAccountItem(noAccount, () => router.visit('/transactions?account=none')));

        if (unparsedSms > 0) {
            items.push({
                key: 'sms',
                tile: (
                    <span className="grid size-9 place-items-center rounded-[10px] bg-secondary text-muted-foreground ring-1 ring-border ring-inset">
                        <ChatCircleTextIcon size={18} weight="bold" aria-hidden="true" />
                    </span>
                ),
                title: unparsedSms === 1 ? '1 SMS couldn’t be read' : `${unparsedSms} SMS couldn’t be read`,
                detail: 'Fix the text or delete it',
                action: 'Review',
                onAction: () => requestAdd('sms'),
            });
        }

        return items;
    }, [data]);

    const firstRunDone = () => {
        load();
        router.reload({ only: ['nav'] });
    };

    let content: React.ReactNode;

    if (!data) {
        content = error ? (
            <EmptyState
                title="Couldn’t load your home"
                body="Check your connection and try again."
                action={<Button onClick={load}>Try again</Button>}
            />
        ) : (
            <HomeSkeleton />
        );
    } else if (data.stage === 'new') {
        content = <FirstRun onDone={firstRunDone} />;
    } else {
        const isFull = data.stage === 'full';
        const showInsights = isFull && data.insights.length > 0;
        // Goals sit with the budgets; data.goals is missing from a cached response of an older server
        const hasRings = data.budgets.length > 0 || (data.goals ?? []).length > 0;
        const suggestion = data.suggestion && (
            <BudgetSuggestion suggestion={data.suggestion} index={showInsights ? 4 : 3} onDismissed={() => setData({ ...data, suggestion: null })} />
        );

        content = (
            <>
                <PageHeader eyebrow="This month" title={monthName(new Date())} actions={<AddButton />} />

                <NeedsYou items={needsYou} index={1} />

                <div className="grid gap-3.5 md:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)] md:[&:has(>:only-child)]:grid-cols-1">
                    <MonthCard month={data.month} index={2} />
                    {showInsights ? <Insights insights={data.insights} index={3} /> : suggestion}
                </div>

                <div className="grid gap-3.5 md:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)] md:[&:has(>:only-child)]:grid-cols-1">
                    {hasRings ? (
                        <BudgetRings
                            budgets={data.budgets}
                            goals={data.goals ?? []}
                            index={4}
                            onOpen={(id) => setDetail({ kind: 'budget', id })}
                            onOpenGoal={(id) => setDetail({ kind: 'goal', id })}
                        />
                    ) : (
                        showInsights && suggestion
                    )}
                    {data.recent.length > 0 && (
                        <Recent transactions={data.recent} index={5} onChooseCategory={() => setDetail({ kind: 'brands' })} onOpenTransfer={setLeg} />
                    )}
                </div>
            </>
        );
    }

    return (
        <Authenticated auth={auth}>
            <Head title="Home" />

            <div className="mx-auto grid w-full max-w-[1100px] gap-3.5 px-4 pt-6 md:px-6 md:pt-7">{content}</div>

            <DetailSheet detail={detail} brands={data?.needs_you.brands.items ?? []} onClose={closeDetail} />
            <ChooseAccountSheet
                number={choosing}
                accounts={accounts}
                onClose={() => setChoosing(null)}
                onDone={() => {
                    setChoosing(null);
                    // The home reloads, so the item checks off; the sidebar's balances come with the props
                    accountsChanged();
                }}
            />
            {/* Both reload the home (and the sidebar's balances) when something changes, so the items check off */}
            <TransferSheet leg={leg} onClose={() => setLeg(null)} />
            <TransferSuggestions pairs={checking} onClose={() => setChecking(null)} />
        </Authenticated>
    );
}
