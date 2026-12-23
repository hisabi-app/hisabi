import { useCallback, useEffect, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { ArchiveIcon, ArrowCounterClockwiseIcon, CaretLeftIcon, DotsThreeIcon, PencilSimpleIcon, TrashIcon } from '@phosphor-icons/react';

import Authenticated from '@/Layouts/Authenticated';
import { CloseAccount, DeleteAccount } from '@/components/Accounts/AccountDialogs';
import AccountSheet from '@/components/Accounts/AccountSheet';
import Activity, { type CheckFocus } from '@/components/Accounts/Activity';
import BalanceChart from '@/components/Accounts/BalanceChart';
import RangeControl from '@/components/Accounts/RangeControl';
import UpdateBalance from '@/components/Accounts/UpdateBalance';
import {
    checkFromSearch,
    cycleLine,
    dayLabel,
    dueLine,
    limitLine,
    limitPercentage,
    shownInMain,
    signedAmount,
    statusText,
} from '@/components/Accounts/format';
import { kindLook } from '@/components/Accounts/kinds';
import { accountsChanged } from '@/components/Accounts/refresh';
import type { AccountDetail, AccountSummary, ActivityTransaction, BalancePoint, SeriesPeriod } from '@/components/Accounts/types';
import { isLeg } from '@/components/Transfers/format';
import TransferSheet from '@/components/Transfers/TransferSheet';
import type { TransferLeg } from '@/components/Transfers/types';
import CountUp from '@/components/Wallet/CountUp';
import EmptyState from '@/components/Wallet/EmptyState';
import PageHeader from '@/components/Wallet/PageHeader';
import Panel from '@/components/Wallet/Panel';
import { isForeign, mainCurrency } from '@/components/Wallet/format';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Skeleton } from '@/components/ui/skeleton';
import EditTransaction from '@/pages/Transaction/Edit';
import { getAllBrands } from '@/Api';
import { AccountRequestError, getAccount, getAccountSeries, reopenAccount } from '@/Api/accounts';
import { useDataChanged } from '@/hooks/useDataChanged';
import { cn } from '@/lib/utils';

const PERIODS: { value: SeriesPeriod; label: string }[] = [
    { value: '1m', label: '1M' },
    { value: '6m', label: '6M' },
    { value: '1y', label: '1Y' },
    { value: 'all', label: 'All' },
];

const DEFAULT_PERIOD: SeriesPeriod = '6m';

function BackLink() {
    return (
        <Link
            href="/accounts"
            className="rise -mb-1.5 inline-flex w-fit items-center gap-0.5 rounded text-[13px] font-medium text-muted-foreground hover:text-foreground"
        >
            <CaretLeftIcon size={13} weight="bold" aria-hidden="true" />
            Accounts
        </Link>
    );
}

interface BalanceCardProps {
    detail: AccountDetail;
    version: number;
    index: number;
    // Brings the check that's off into view in the activity
    onReview: () => void;
}

// The balance (or what's owed) now, what to know about it, a card's limit, and the line it drew
function BalanceCard({ detail, version, index, onReview }: BalanceCardProps) {
    const { account, last_check: lastCheck, due } = detail;
    const [period, setPeriod] = useState<SeriesPeriod>(DEFAULT_PERIOD);
    const [points, setPoints] = useState<BalancePoint[] | null>(null);
    const [shownPeriod, setShownPeriod] = useState<SeriesPeriod>(DEFAULT_PERIOD);

    useEffect(() => {
        let cancelled = false;

        getAccountSeries(account.id, period)
            .then((loaded: BalancePoint[]) => {
                if (cancelled) return;
                setPoints(loaded);
                setShownPeriod(period);
            })
            .catch(() => !cancelled && setPoints((current) => current ?? []));

        return () => {
            cancelled = true;
        };
    }, [account.id, period, version]);

    // Whether it matches the bank, in words; without that to say (no checks, or a kind that isn't compared), when it was last checked
    const matching = statusText(detail.status);
    const off = detail.status?.state === 'off' && matching !== null;
    const status = [
        !matching && lastCheck && `Balance checked on ${dayLabel(lastCheck.at)}`,
        account.closed_on && `Closed on ${dayLabel(account.closed_on)}`,
        account.exclude_from_totals && 'Not in net worth',
    ]
        .filter(Boolean)
        .join(' · ');
    const limit = account.kind === 'credit_card' && account.credit_limit ? account.credit_limit : null;
    const available = limit !== null ? (account.available ?? limit - account.shown) : 0;
    const cycle = account.is_debt ? cycleLine(account.kind === 'credit_card' ? account.statement_day : null, account.due_day) : null;
    // With less than two points there's no line; the control stays once the owner has picked another range
    const hasLine = points !== null && points.length > 1;
    const showControl = hasLine || (points !== null && shownPeriod !== DEFAULT_PERIOD) || period !== DEFAULT_PERIOD;
    // In another currency: the big number is its own, and what it comes to in the app's sits muted under it
    const main = mainCurrency();
    const foreign = isForeign(account.currency, main);
    const inMain = foreign ? shownInMain(account, main) : null;

    return (
        <Panel index={index}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                    <p className="text-[38px] leading-[1.1] font-bold tracking-[-0.03em] font-rounded">
                        <small className="mr-1.5 text-[0.42em] font-semibold tracking-normal text-muted-foreground">
                            {account.is_debt ? `Owed ${account.currency}` : account.currency}
                        </small>
                        <CountUp value={account.shown} format={(value) => signedAmount(value, 2)} />
                    </p>
                    {foreign &&
                        (inMain !== null ? (
                            <p className="mt-0.5 text-[15px] font-semibold text-muted-foreground font-rounded tabular">
                                <small className="mr-1 text-[0.8em] font-semibold">{main}</small>
                                {signedAmount(inMain, 2)}
                            </p>
                        ) : (
                            <p className="mt-0.5 text-[13px] text-muted-foreground">
                                No rate for {account.currency} yet ·{' '}
                                <Link href="/settings#rates" className="font-semibold text-info hover:underline">
                                    Set one
                                </Link>
                            </p>
                        ))}
                    {(matching || status) && (
                        <p className="mt-1 text-[13px] text-muted-foreground">
                            {matching && <span className={cn(off && 'font-semibold text-warning tabular')}>{matching}</span>}
                            {off && (
                                <>
                                    {' · '}
                                    <button type="button" onClick={onReview} className="font-semibold text-info hover:underline">
                                        Review
                                    </button>
                                </>
                            )}
                            {matching && status && ' · '}
                            {status}
                        </p>
                    )}
                </div>
                {showControl && <RangeControl options={PERIODS} value={period} onChange={setPeriod} label="Balance over" />}
            </div>

            {limit !== null && (
                <div className="mt-4 grid max-w-md gap-1.5">
                    <span className="block h-2 overflow-hidden rounded-full bg-track" aria-hidden="true">
                        <span
                            className="grow-x block h-full rounded-full bg-foreground"
                            style={{ width: `${limitPercentage(limit - available, limit)}%` }}
                        />
                    </span>
                    <p className={cn('text-[13px] font-rounded tabular', available < 0 ? 'text-destructive' : 'text-muted-foreground')}>
                        {limitLine(available, limit)}
                    </p>
                </div>
            )}
            {/* From 5 days before a due date, what's left to pay says more than the cycle */}
            {due ? (
                <p className={cn('text-[13px] font-semibold font-rounded tabular', limit !== null ? 'mt-0.5' : 'mt-1.5')}>{dueLine(due)}</p>
            ) : (
                cycle && <p className={cn('text-[13px] text-muted-foreground', limit !== null ? 'mt-0.5' : 'mt-1.5')}>{cycle}</p>
            )}

            {points === null && <Skeleton className="mt-4 h-36 w-full" />}
            {hasLine && (
                <div className="mt-4">
                    <BalanceChart
                        key={`${shownPeriod}-${account.id}`}
                        points={points}
                        currency={account.currency}
                        owed={account.is_debt}
                        label={account.is_debt ? `What ${account.name} owed over time` : `${account.name}’s balance over time`}
                    />
                </div>
            )}
            {points !== null && !hasLine && showControl && (
                <p className="mt-4 text-[13px] text-muted-foreground">Not enough history to draw for this range yet.</p>
            )}
        </Panel>
    );
}

function ShowSkeleton() {
    return (
        <div className="grid gap-3.5" aria-busy="true" aria-label="Loading">
            <div className="grid gap-2">
                <Skeleton className="h-3.5 w-24" />
                <Skeleton className="h-8 w-48" />
            </div>
            <div className="rounded-2xl bg-card p-[18px] shadow-card">
                <Skeleton className="h-10 w-56" />
                <Skeleton className="mt-2 h-3.5 w-40" />
                <Skeleton className="mt-5 h-32 w-full" />
            </div>
            <div className="rounded-2xl bg-card p-[18px] shadow-card">
                <Skeleton className="h-4 w-20" />
                <Skeleton className="mt-4 h-9 w-full" />
                <Skeleton className="mt-3 h-9 w-full" />
                <Skeleton className="mt-3 h-9 w-full" />
            </div>
        </div>
    );
}

function AccountPage({ accountId }: { accountId: number }) {
    const [detail, setDetail] = useState<AccountDetail | null>(null);
    const [error, setError] = useState<'gone' | 'failed' | null>(null);
    // Bumped when anything changed, so the chart and the activity reload with the balance
    const [version, setVersion] = useState(0);
    const [editing, setEditing] = useState(false);
    const [updating, setUpdating] = useState(false);
    const [closing, setClosing] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [notice, setNotice] = useState<string | null>(null);
    const [transaction, setTransaction] = useState<(ActivityTransaction & { account: AccountSummary | null }) | null>(null);
    const [brands, setBrands] = useState<any[] | null>(null);
    const [leg, setLeg] = useState<TransferLeg | null>(null);
    // Needs you's Review opens the page at a check (?check=); the status line's Review asks again with a new nonce
    const [focus, setFocus] = useState<CheckFocus | null>(() => {
        const checkId = checkFromSearch(window.location.search);

        return checkId ? { checkId, nonce: 0 } : null;
    });

    const review = () => {
        const status = detail?.status;
        if (status?.state !== 'off') return;

        setFocus((current) => ({ checkId: status.check_id ?? null, day: status.day, nonce: (current?.nonce ?? 0) + 1 }));
    };

    const load = useCallback(() => {
        getAccount(accountId)
            .then((loaded: AccountDetail) => {
                setDetail(loaded);
                setError(null);
            })
            .catch((reason: unknown) => setError(reason instanceof AccountRequestError && reason.status === 404 ? 'gone' : 'failed'));
    }, [accountId]);

    useEffect(load, [load]);
    useDataChanged(() => {
        load();
        setVersion((current) => current + 1);
    });

    // The usual edit, as on the Transactions page; it needs the brands to pick from
    const openTransaction = (picked: ActivityTransaction) => {
        // It's on this account, which the activity rows don't repeat; the edit's account picker starts there
        const forEdit = {
            ...picked,
            created_at: picked.created_at.slice(0, 10),
            account: detail
                ? { id: detail.account.id, name: detail.account.name, kind: detail.account.kind, currency: detail.account.currency }
                : null,
        };
        if (brands) {
            setTransaction(forEdit);
            return;
        }

        getAllBrands()
            .then(({ data }: { data: { allBrands: any[] } }) => {
                setBrands(data.allBrands);
                setTransaction(forEdit);
            })
            .catch(() => setNotice('Couldn’t open the transaction. Try again.'));
    };

    // A transfer leg opens its transfer; it's on this account, which the activity rows don't repeat
    const openTransfer = (picked: ActivityTransaction) => {
        if (!isLeg(picked)) return;

        setLeg({
            ...picked,
            account: detail
                ? { id: detail.account.id, name: detail.account.name, kind: detail.account.kind, currency: detail.account.currency }
                : null,
        });
    };

    const reopen = () => {
        if (!detail) return;

        setNotice(null);
        reopenAccount(detail.account.id)
            .then(accountsChanged)
            .catch(() => setNotice('Couldn’t reopen the account. Try again.'));
    };

    if (!detail) {
        return (
            <div className="mx-auto grid w-full max-w-[1100px] gap-3.5 px-4 pt-6 md:px-6 md:pt-7">
                <Head title="Account" />
                <BackLink />
                {error === 'gone' && (
                    <div className="rise rounded-2xl bg-card shadow-card">
                        <EmptyState title="This account isn’t here" body="It may have been deleted." />
                    </div>
                )}
                {error === 'failed' && (
                    <div className="rise rounded-2xl bg-card shadow-card">
                        <EmptyState
                            title="Couldn’t load this account"
                            body="Check your connection and try again."
                            action={<Button onClick={load}>Try again</Button>}
                        />
                    </div>
                )}
                {error === null && <ShowSkeleton />}
            </div>
        );
    }

    const { account } = detail;

    const actions = (
        <>
            <Button variant="secondary" onClick={() => setUpdating(true)}>
                Update balance
            </Button>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button variant="secondary" size="icon" aria-label={`More for ${account.name}`}>
                        <DotsThreeIcon size={18} weight="bold" aria-hidden="true" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="w-[180px]">
                    <DropdownMenuItem onSelect={() => setEditing(true)}>
                        <PencilSimpleIcon aria-hidden="true" />
                        Edit
                    </DropdownMenuItem>
                    {account.closed_on ? (
                        <DropdownMenuItem onSelect={reopen}>
                            <ArrowCounterClockwiseIcon aria-hidden="true" />
                            Reopen
                        </DropdownMenuItem>
                    ) : (
                        <DropdownMenuItem onSelect={() => setClosing(true)}>
                            <ArchiveIcon aria-hidden="true" />
                            Close
                        </DropdownMenuItem>
                    )}
                    <DropdownMenuSeparator />
                    <DropdownMenuItem variant="destructive" onSelect={() => setDeleting(true)}>
                        <TrashIcon aria-hidden="true" />
                        Delete
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </>
    );

    return (
        <>
            <Head title={account.name} />

            <div className="mx-auto grid w-full max-w-[1100px] gap-3.5 px-4 pt-6 md:px-6 md:pt-7">
                <BackLink />
                <PageHeader eyebrow={kindLook(account.kind).label} title={account.name} actions={actions} />
                {notice && <p className="px-1 text-sm text-destructive">{notice}</p>}

                <BalanceCard detail={detail} version={version} index={1} onReview={review} />
                <Activity
                    accountId={account.id}
                    version={version}
                    isDebt={account.is_debt}
                    currency={isForeign(account.currency) ? account.currency : null}
                    index={2}
                    onOpenTransaction={openTransaction}
                    onOpenTransfer={openTransfer}
                    onCheckRemoved={accountsChanged}
                    onCheckSettled={accountsChanged}
                    focus={focus}
                />
            </div>

            <UpdateBalance
                open={updating}
                account={account}
                onClose={() => setUpdating(false)}
                onSaved={() => {
                    setUpdating(false);
                    accountsChanged();
                }}
            />
            <AccountSheet
                open={editing}
                account={account}
                // Its currency is set once it has transactions; without counts (an older server) the server says so
                hasTransactions={(detail.counts?.transactions ?? 0) > 0}
                onClose={() => setEditing(false)}
                onSaved={() => {
                    setEditing(false);
                    accountsChanged();
                }}
            />
            <CloseAccount
                open={closing}
                account={account}
                onClose={() => setClosing(false)}
                onClosed={() => {
                    setClosing(false);
                    accountsChanged();
                }}
            />
            <DeleteAccount open={deleting} detail={detail} onClose={() => setDeleting(false)} onDeleted={() => router.visit('/accounts')} />
            <EditTransaction
                transaction={transaction}
                brands={brands ?? []}
                onUpdate={accountsChanged}
                onDelete={accountsChanged}
                onClose={() => setTransaction(null)}
            />
            <TransferSheet leg={leg} onClose={() => setLeg(null)} />
        </>
    );
}

export default function Show({ auth, accountId }: { auth: any; accountId: number }) {
    return (
        <Authenticated auth={auth} accountId={Number(accountId)}>
            {/* Moving from one account to another starts the page over */}
            <AccountPage key={accountId} accountId={Number(accountId)} />
        </Authenticated>
    );
}
