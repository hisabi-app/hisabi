import { useCallback, useEffect, useState } from 'react';
import { Head } from '@inertiajs/react';
import { CaretDownIcon, PlusIcon } from '@phosphor-icons/react';

import Authenticated from '@/Layouts/Authenticated';
import AccountRow from '@/components/Accounts/AccountRow';
import AccountSheet from '@/components/Accounts/AccountSheet';
import BalanceChart from '@/components/Accounts/BalanceChart';
import RangeControl from '@/components/Accounts/RangeControl';
import { countOf, signedAmount } from '@/components/Accounts/format';
import { accountsChanged } from '@/components/Accounts/refresh';
import type { AccountGroup, AccountsIndex, BalancePoint, NetWorthPeriod } from '@/components/Accounts/types';
import CountUp from '@/components/Wallet/CountUp';
import EmptyState from '@/components/Wallet/EmptyState';
import PageHeader from '@/components/Wallet/PageHeader';
import Panel from '@/components/Wallet/Panel';
import { Button } from '@/components/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Skeleton } from '@/components/ui/skeleton';
import { getAccounts, getNetWorthSeries } from '@/Api/accounts';
import { useDataChanged } from '@/hooks/useDataChanged';
import { cn } from '@/lib/utils';

const PERIODS: { value: NetWorthPeriod; label: string }[] = [
    { value: '1y', label: '1Y' },
    { value: 'all', label: 'All' },
];

// Cards and loans are what's owed
const DEBT_GROUPS = ['cards', 'loans'];

function AddAccountButton({ onClick }: { onClick: () => void }) {
    return (
        <Button onClick={onClick}>
            <PlusIcon weight="bold" aria-hidden="true" />
            Add account
        </Button>
    );
}

// Net worth now, and how it moved month by month
function NetWorth({ data, version, index }: { data: AccountsIndex; version: number; index: number }) {
    const [period, setPeriod] = useState<NetWorthPeriod>('1y');
    const [points, setPoints] = useState<BalancePoint[] | null>(null);
    const [shownPeriod, setShownPeriod] = useState<NetWorthPeriod>('1y');

    useEffect(() => {
        let cancelled = false;

        getNetWorthSeries(period)
            .then((loaded: BalancePoint[]) => {
                if (cancelled) return;
                setPoints(loaded);
                setShownPeriod(period);
            })
            .catch(() => !cancelled && setPoints((current) => current ?? []));

        return () => {
            cancelled = true;
        };
    }, [period, version]);

    // A line needs two points; with one month of history there's nothing to draw yet
    const hasChart = points !== null && (points.length > 1 || shownPeriod !== '1y');

    return (
        <Panel index={index}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <p className="text-[40px] leading-[1.1] font-bold tracking-[-0.03em] font-rounded">
                    <small className="mr-1 text-[0.45em] font-semibold tracking-normal text-muted-foreground">{data.currency}</small>
                    <CountUp value={data.net_worth} format={(value) => signedAmount(value)} />
                </p>
                {hasChart && <RangeControl options={PERIODS} value={period} onChange={setPeriod} label="Net worth over" />}
            </div>
            <div className={cn(hasChart || points === null ? 'mt-4' : 'hidden')}>
                {points === null ? (
                    <Skeleton className="h-36 w-full" />
                ) : (
                    points.length > 1 && (
                        <BalanceChart key={shownPeriod} points={points} currency={data.currency} label="Net worth at the end of each month" />
                    )
                )}
            </div>
        </Panel>
    );
}

function GroupPanel({ group, index }: { group: AccountGroup; index: number }) {
    const owed = DEBT_GROUPS.includes(group.key);

    return (
        <Panel
            title={group.label}
            index={index}
            aside={
                <p className="text-[15px] font-semibold font-rounded tabular">
                    {signedAmount(group.total, 2)}
                    {owed && <span className="font-sans font-normal text-muted-foreground"> owed</span>}
                </p>
            }
        >
            <div className="divide-y">
                {group.accounts.map((account) => (
                    <AccountRow key={account.id} account={account} />
                ))}
            </div>
        </Panel>
    );
}

function AccountsSkeleton() {
    return (
        <div className="grid gap-3.5" aria-busy="true" aria-label="Loading">
            <div className="grid gap-2">
                <Skeleton className="h-3.5 w-20" />
                <Skeleton className="h-8 w-40" />
            </div>
            <div className="rounded-2xl bg-card p-[18px] shadow-card">
                <Skeleton className="h-10 w-52" />
                <Skeleton className="mt-5 h-32 w-full" />
            </div>
            <div className="grid gap-3.5 md:grid-cols-2">
                {[0, 1].map((key) => (
                    <div key={key} className="rounded-2xl bg-card p-[18px] shadow-card">
                        <Skeleton className="h-4 w-28" />
                        <Skeleton className="mt-4 h-9 w-full" />
                        <Skeleton className="mt-3 h-9 w-full" />
                    </div>
                ))}
            </div>
        </div>
    );
}

export default function Index({ auth }: { auth: any }) {
    const [data, setData] = useState<AccountsIndex | null>(null);
    const [error, setError] = useState(false);
    // Bumped when transactions or accounts change, so the chart reloads with the list
    const [version, setVersion] = useState(0);
    const [adding, setAdding] = useState(false);

    const load = useCallback(() => {
        getAccounts()
            .then((loaded: AccountsIndex) => {
                setData(loaded);
                setError(false);
            })
            .catch(() => setError(true));
    }, []);

    useEffect(load, [load]);
    useDataChanged(() => {
        load();
        setVersion((current) => current + 1);
    });

    const onSaved = () => {
        setAdding(false);
        accountsChanged();
    };

    const add = () => setAdding(true);
    const empty = data !== null && data.groups.length === 0 && data.closed.length === 0;

    let content: React.ReactNode;

    if (!data) {
        content = error ? (
            <EmptyState
                title="Couldn’t load your accounts"
                body="Check your connection and try again."
                action={<Button onClick={load}>Try again</Button>}
            />
        ) : (
            <AccountsSkeleton />
        );
    } else if (empty) {
        content = (
            <>
                <PageHeader title="Accounts" />
                <div className="rise rounded-2xl bg-card shadow-card" style={{ '--i': 1 } as React.CSSProperties}>
                    <EmptyState
                        title="Add your accounts"
                        body="Each SMS finds its account by the card number in it."
                        action={<AddAccountButton onClick={add} />}
                    />
                </div>
            </>
        );
    } else {
        const closedIndex = data.groups.length + 2;

        content = (
            <>
                <PageHeader eyebrow="Accounts" title="Net worth" actions={<AddAccountButton onClick={add} />} />

                <NetWorth data={data} version={version} index={1} />

                {data.groups.length > 0 && (
                    <div className="grid items-start gap-3.5 md:grid-cols-2">
                        {data.groups.map((group, i) => (
                            <GroupPanel key={group.key} group={group} index={i + 2} />
                        ))}
                    </div>
                )}

                {data.closed.length > 0 && (
                    <Collapsible className="rise" style={{ '--i': closedIndex } as React.CSSProperties}>
                        <CollapsibleTrigger className="group inline-flex items-center gap-1 rounded px-1 text-[13px] font-semibold text-muted-foreground hover:text-foreground">
                            {countOf(data.closed.length, 'closed account', 'closed accounts')}
                            <CaretDownIcon
                                size={12}
                                weight="bold"
                                aria-hidden="true"
                                className="transition-transform duration-200 ease-out-quint group-data-[state=open]:rotate-180 motion-reduce:transition-none"
                            />
                        </CollapsibleTrigger>
                        <CollapsibleContent className="pt-2.5">
                            <Panel>
                                <div className="divide-y">
                                    {data.closed.map((account) => (
                                        <AccountRow key={account.id} account={account} />
                                    ))}
                                </div>
                            </Panel>
                        </CollapsibleContent>
                    </Collapsible>
                )}
            </>
        );
    }

    return (
        <Authenticated auth={auth}>
            <Head title="Accounts" />

            <div className="mx-auto grid w-full max-w-[1100px] gap-3.5 px-4 pt-6 md:px-6 md:pt-7">{content}</div>

            <AccountSheet open={adding} account={null} onClose={() => setAdding(false)} onSaved={onSaved} />
        </Authenticated>
    );
}
