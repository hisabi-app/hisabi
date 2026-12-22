import { useEffect, useMemo, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { debounce } from 'lodash';
import { format, isThisYear, isToday, isYesterday, parseISO } from 'date-fns';
import { MagnifyingGlassIcon, X } from '@phosphor-icons/react';

import Authenticated from '@/Layouts/Authenticated';
import ChangeAccount from './ChangeAccount';
import ChangeBrand from './ChangeBrand';
import Edit from './Edit';
import Filters from './Filters';
import SelectionBar from './SelectionBar';
import SelectTile from './SelectTile';
import { useOpenAccounts } from '@/components/Accounts/useOpenAccounts';
import DetailSheet from '@/components/Home/DetailSheet';
import { CurrencyCode } from '@/components/Home/TransactionRow';
import type { Detail, UncategorizedBrand } from '@/components/Home/types';
import { legDirection, settleQuestion, transferAmount, transferTitle } from '@/components/Transfers/format';
import TransferSheet from '@/components/Transfers/TransferSheet';
import TransferTile from '@/components/Transfers/TransferTile';
import type { TransferLeg } from '@/components/Transfers/types';
import EmptyState from '@/components/Wallet/EmptyState';
import AddButton from '@/components/Shell/AddButton';
import PageHeader from '@/components/Wallet/PageHeader';
import { amount, money } from '@/components/Wallet/format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { getAllBrands, getTransactions } from '@/Api';
import { getAllCategories } from '@/Api/categories';
import { getHome } from '@/Api/home';
import { useDataChanged } from '@/hooks/useDataChanged';
import { cn } from '@/lib/utils';
import { daySpent, isMoneyIn, rowAmount, rowCurrency, rowLine } from '@/Utils/transactions';

const dayLabel = (date: string) => {
    const day = parseISO(date);
    if (isToday(day)) return 'Today';
    if (isYesterday(day)) return 'Yesterday';

    return format(day, isThisYear(day) ? 'EEEE d MMM' : 'EEEE d MMM yyyy');
};

// One row for the whole transfer: grey arrows, "Everyday → Travel card", "Card payment" (and the note) under it, and the amount
// muted with no sign: money moved, nothing spent. A leg still waiting for its other side asks where it went.
function TransferListRow({ leg, selecting, onOpen }: { leg: TransferLeg; selecting: boolean; onOpen: (leg: TransferLeg) => void }) {
    const waiting = leg.transfer.waiting;
    const question = waiting ? settleQuestion(legDirection(leg)) : null;
    const rest = rowLine(waiting ? null : leg.transfer.label, leg.note);

    return (
        <div className="grid grid-cols-[36px_minmax(0,1fr)_auto] items-center gap-x-3 py-2.5">
            <TransferTile className="row-span-2" />
            {selecting ? (
                <span className="min-w-0 truncate font-semibold">{transferTitle(leg)}</span>
            ) : (
                <button type="button" onClick={() => onOpen(leg)} className="min-w-0 truncate text-left font-semibold hover:underline">
                    {transferTitle(leg)}
                </button>
            )}
            <p className="col-start-2 truncate text-[12.5px] text-muted-foreground">
                {question &&
                    (selecting ? (
                        question
                    ) : (
                        <button type="button" onClick={() => onOpen(leg)} className="font-semibold text-info hover:underline">
                            {question}
                        </button>
                    ))}
                {rest && (
                    <span>
                        {question ? ' · ' : ''}
                        {rest}
                    </span>
                )}
            </p>
            <p className="col-start-3 row-span-2 row-start-1 text-right text-sm font-semibold text-muted-foreground font-rounded tabular">
                <CurrencyCode code={rowCurrency(leg)} />
                {transferAmount(leg)}
            </p>
        </div>
    );
}

export default function Index({ auth }: { auth: any }) {
    const urlParams = new URLSearchParams(window.location.search);
    const initialSearch = urlParams.get('search') || '';
    const initialFilters = {
        brandId: urlParams.get('brand') || '',
        categoryId: urlParams.get('category') || '',
        dateFrom: urlParams.get('dateFrom') || '',
        dateTo: urlParams.get('dateTo') || '',
        // An account's id, or "none" for the ones without (Needs you links here)
        accountId: urlParams.get('account') || '',
    };

    const [transactions, setTransactions] = useState<any[]>([]);
    const [allBrands, setAllBrands] = useState<any[]>([]);
    const [allCategories, setAllCategories] = useState<any[]>([]);
    const [currentPage, setCurrentPage] = useState(1);
    const [hasMorePages, setHasMorePages] = useState(true);
    const [searchQuery, setSearchQuery] = useState(initialSearch);
    const [loading, setLoading] = useState(true);
    const [editItem, setEditItem] = useState(null);
    const [filters, setFilters] = useState(initialFilters);
    const [reloadKey, setReloadKey] = useState(0);
    const [detail, setDetail] = useState<Detail>(null);
    const [uncategorized, setUncategorized] = useState<UncategorizedBrand[]>([]);
    const [selected, setSelected] = useState<Set<number>>(new Set());
    const [changingBrand, setChangingBrand] = useState(false);
    const [changingAccount, setChangingAccount] = useState(false);
    // A transfer's row opens the transfer instead of the edit
    const [leg, setLeg] = useState<TransferLeg | null>(null);
    const { accounts } = useOpenAccounts();

    useEffect(() => {
        getAllBrands()
            .then(({ data }) => setAllBrands(data.allBrands))
            .catch(console.error);
        getAllCategories()
            .then(({ data }) => setAllCategories(data.allCategories))
            .catch(console.error);
    }, []);

    useEffect(() => {
        setLoading(true);

        getTransactions(currentPage, searchQuery, filters)
            .then(({ data }) => {
                setTransactions((current) => (currentPage === 1 ? data.transactions.data : [...current, ...data.transactions.data]));
                setHasMorePages(data.transactions.paginatorInfo.hasMorePages);
            })
            .catch(console.error)
            .finally(() => setLoading(false));
    }, [currentPage, searchQuery, filters, reloadKey]);

    // Added from the sidebar or parsed from an SMS
    const reload = () => {
        setCurrentPage(1);
        setReloadKey((key) => key + 1);
    };
    useDataChanged(reload);

    const onUpdate = (updated: any) =>
        setTransactions((current) => current.map((transaction) => (transaction.id === updated.id ? updated : transaction)));
    const onDelete = (deleted: any) => setTransactions((current) => current.filter((transaction) => transaction.id != deleted.id));

    // Transfers aren't selected: a brand or account change belongs to their own sheet
    const selectable = useMemo(() => transactions.filter((transaction) => !transaction.transfer), [transactions]);
    // Only what's on screen counts as selected, so a search or a reload never moves rows out of sight
    const chosen = useMemo(() => selectable.filter((transaction) => selected.has(transaction.id)), [selectable, selected]);
    const selecting = chosen.length > 0;
    const allSelected = selecting && chosen.length === selectable.length;

    const toggle = (id: number) =>
        setSelected((current) => {
            const next = new Set(current);
            next.has(id) ? next.delete(id) : next.add(id);
            return next;
        });
    const clearSelection = () => setSelected(new Set());

    useEffect(() => {
        if (!selecting || changingBrand || changingAccount) return;

        const onKeyDown = (event: KeyboardEvent) => event.key === 'Escape' && clearSelection();
        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [selecting, changingBrand, changingAccount]);

    const onMoved = (moved: any[]) => {
        const byId = new Map(moved.map((transaction) => [transaction.id, transaction]));
        setTransactions((current) => current.map((transaction) => byId.get(transaction.id) ?? transaction));
        setChangingBrand(false);
        setChangingAccount(false);
        clearSelection();
        // The sidebar's counts (transactions without a brand) and the accounts' balances come with the props
        router.reload({ only: ['nav'] });
    };

    const performSearch = useMemo(
        () =>
            debounce((event: any) => {
                const value = event.target.value ?? '';
                const url = new URL(window.location.href);
                value ? url.searchParams.set('search', value) : url.searchParams.delete('search');
                window.history.pushState({}, '', url);

                setCurrentPage(1);
                setSearchQuery(value);
            }, 300),
        [],
    );

    const applyFilters = (next: typeof initialFilters) => {
        const url = new URL(window.location.href);
        next.brandId ? url.searchParams.set('brand', next.brandId) : url.searchParams.delete('brand');
        next.categoryId ? url.searchParams.set('category', next.categoryId) : url.searchParams.delete('category');
        next.accountId ? url.searchParams.set('account', next.accountId) : url.searchParams.delete('account');
        if (next.dateFrom && next.dateTo) {
            url.searchParams.set('dateFrom', next.dateFrom);
            url.searchParams.set('dateTo', next.dateTo);
        } else {
            url.searchParams.delete('dateFrom');
            url.searchParams.delete('dateTo');
        }
        window.history.pushState({}, '', url);

        setCurrentPage(1);
        setFilters(next);
    };

    const chooseCategories = () => {
        getHome()
            .then((home: any) => {
                setUncategorized(home.needs_you.brands.items);
                setDetail({ kind: 'brands' });
            })
            .catch(console.error);
    };

    const groups = useMemo(() => {
        const byDay = new Map<string, any[]>();
        transactions.forEach((transaction) => byDay.set(transaction.created_at, [...(byDay.get(transaction.created_at) ?? []), transaction]));

        // Only EXPENSES counts as spending (the Ledger's rule); a brandless or categoryless row isn't a known expense.
        return [...byDay.entries()].map(([day, items]) => ({
            day,
            items,
            spent: daySpent(items),
        }));
    }, [transactions]);

    const chips = [
        filters.brandId && {
            key: 'brand',
            label: filters.brandId === 'none' ? 'No brand' : (allBrands.find((brand) => brand.id == filters.brandId)?.name ?? 'Brand'),
            clear: { ...filters, brandId: '' },
        },
        filters.categoryId && {
            key: 'category',
            label: allCategories.find((category) => category.id == filters.categoryId)?.name ?? 'Category',
            clear: { ...filters, categoryId: '' },
        },
        filters.accountId && {
            key: 'account',
            label:
                filters.accountId === 'none'
                    ? 'No account'
                    : (accounts.find((account) => account.id === Number(filters.accountId))?.name ?? 'Account'),
            clear: { ...filters, accountId: '' },
        },
        filters.dateFrom &&
            filters.dateTo && {
                key: 'date',
                label: `${format(parseISO(filters.dateFrom), 'd MMM')} to ${format(parseISO(filters.dateTo), 'd MMM yyyy')}`,
                clear: { ...filters, dateFrom: '', dateTo: '' },
            },
    ].filter(Boolean) as { key: string; label: string; clear: typeof initialFilters }[];

    const filtered = Boolean(searchQuery) || chips.length > 0;

    return (
        <Authenticated auth={auth}>
            <Head title="Transactions" />

            <Edit transaction={editItem} brands={allBrands} onUpdate={onUpdate} onDelete={onDelete} onClose={() => setEditItem(null)} />
            <ChangeBrand open={changingBrand} transactions={chosen} brands={allBrands} onMoved={onMoved} onClose={() => setChangingBrand(false)} />
            <ChangeAccount open={changingAccount} transactions={chosen} onMoved={onMoved} onClose={() => setChangingAccount(false)} />
            {/* A change reloads the list (and the sidebar's balances) */}
            <TransferSheet leg={leg} onClose={() => setLeg(null)} />
            <DetailSheet
                detail={detail}
                brands={uncategorized}
                onClose={() => {
                    setDetail(null);
                    reload();
                }}
            />

            <div className="mx-auto grid w-full max-w-[1100px] gap-3.5 px-4 pt-6 md:px-6 md:pt-7">
                <PageHeader title="Transactions" actions={<AddButton />} />

                <div className="rise flex flex-wrap items-center gap-2" style={{ '--i': 1 } as React.CSSProperties}>
                    <div className="relative w-full sm:w-64">
                        <MagnifyingGlassIcon
                            size={16}
                            className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <Input
                            name="search"
                            placeholder="Search brands, categories, notes"
                            className="pl-9"
                            defaultValue={searchQuery}
                            onChange={performSearch}
                            aria-label="Search transactions"
                        />
                    </div>
                    {chips.map((chip) => (
                        <button
                            key={chip.key}
                            type="button"
                            onClick={() => applyFilters(chip.clear)}
                            className="inline-flex h-9 items-center gap-1.5 rounded-full bg-card px-3.5 text-[13px] font-semibold shadow-card ring-1 ring-border ring-inset hover:bg-secondary"
                            aria-label={`Remove filter ${chip.label}`}
                        >
                            {chip.label}
                            <X size={13} weight="bold" aria-hidden="true" />
                        </button>
                    ))}
                    <div className="ml-auto">
                        <Filters brands={allBrands} categories={allCategories} accounts={accounts} onApply={applyFilters} activeFilters={filters} />
                    </div>
                </div>

                {loading && transactions.length === 0 && (
                    <div className="grid gap-3.5" aria-busy="true">
                        <Skeleton className="h-48 w-full rounded-2xl" />
                        <Skeleton className="h-32 w-full rounded-2xl" />
                    </div>
                )}

                {!loading && transactions.length === 0 && (
                    <EmptyState
                        className="rounded-2xl bg-card shadow-card"
                        title={filtered ? 'No transactions match' : 'No transactions yet'}
                        body={filtered ? 'Try another search or remove a filter.' : 'Paste a bank SMS or add one by hand from Add.'}
                    />
                )}

                {groups.map((group, i) => (
                    <section
                        key={group.day}
                        className={cn('rounded-2xl bg-card px-4 py-3 shadow-card sm:px-[18px]', i < 6 && 'rise')}
                        style={{ '--i': i + 2 } as React.CSSProperties}
                    >
                        <div className="flex items-baseline justify-between gap-3 border-b pb-2">
                            <h2 className="font-bold tracking-[-0.01em]">{dayLabel(group.day)}</h2>
                            {group.spent > 0 && (
                                <span className="text-[13px] text-muted-foreground font-rounded tabular">{money(group.spent, 2)} spent</span>
                            )}
                        </div>
                        <div className="divide-y">
                            {group.items.map((transaction) => {
                                if (transaction.transfer) {
                                    return <TransferListRow key={transaction.id} leg={transaction} selecting={selecting} onOpen={setLeg} />;
                                }

                                const category = transaction.brand.category;
                                const moneyIn = isMoneyIn(transaction);
                                // After the category (or what asks for one): the account it's on and the note
                                const rest = rowLine(transaction.account?.name, transaction.note);

                                return (
                                    <div
                                        key={transaction.id}
                                        // Once something is selected, a click anywhere on a row adds it or takes it out
                                        onClick={selecting ? () => toggle(transaction.id) : undefined}
                                        className={cn(
                                            'grid grid-cols-[36px_minmax(0,1fr)_auto] items-center gap-x-3 py-2.5',
                                            selecting && 'cursor-pointer select-none',
                                        )}
                                    >
                                        <SelectTile
                                            category={category}
                                            selected={selected.has(transaction.id)}
                                            label={`Select ${transaction.brand.name}, ${amount(transaction.amount, 2)}`}
                                            onToggle={() => toggle(transaction.id)}
                                            className="row-span-2"
                                        />
                                        {selecting ? (
                                            <span className="min-w-0 truncate font-semibold">{transaction.brand.name}</span>
                                        ) : (
                                            <button
                                                type="button"
                                                onClick={() => setEditItem(transaction)}
                                                className="min-w-0 truncate text-left font-semibold hover:underline"
                                            >
                                                {transaction.brand.name}
                                            </button>
                                        )}
                                        <p className="col-start-2 truncate text-[12.5px] text-muted-foreground">
                                            {selecting ? (
                                                transaction.brand.id === null ? null : (
                                                    (category?.name ?? 'No category')
                                                )
                                            ) : transaction.brand.id === null ? (
                                                <button
                                                    type="button"
                                                    onClick={() => setEditItem(transaction)}
                                                    className="font-semibold text-info hover:underline"
                                                >
                                                    Choose a brand
                                                </button>
                                            ) : category ? (
                                                category.name
                                            ) : (
                                                <button type="button" onClick={chooseCategories} className="font-semibold text-info hover:underline">
                                                    Choose a category
                                                </button>
                                            )}
                                            {rest && (
                                                <span>
                                                    {selecting && transaction.brand.id === null ? '' : ' · '}
                                                    {rest}
                                                </span>
                                            )}
                                        </p>
                                        <p
                                            className={cn(
                                                'col-start-3 row-span-2 row-start-1 text-right text-sm font-semibold font-rounded tabular',
                                                moneyIn && 'text-success',
                                            )}
                                        >
                                            <CurrencyCode code={rowCurrency(transaction)} />
                                            {rowAmount(transaction)}
                                        </p>
                                    </div>
                                );
                            })}
                        </div>
                    </section>
                ))}

                {transactions.length > 0 && hasMorePages && (
                    <div className="flex justify-center py-2">
                        <Button variant="secondary" disabled={loading} onClick={() => setCurrentPage((page) => page + 1)}>
                            {loading ? 'Loading…' : 'Show more'}
                        </Button>
                    </div>
                )}

                {/* Room for the bar, so it never covers the last rows */}
                {selecting && <div className="h-16" aria-hidden="true" />}
            </div>

            {selecting && (
                <SelectionBar
                    count={chosen.length}
                    allSelected={allSelected}
                    onToggleAll={() => (allSelected ? clearSelection() : setSelected(new Set(selectable.map((transaction) => transaction.id))))}
                    onChangeBrand={() => setChangingBrand(true)}
                    onMoveToAccount={accounts.length > 0 ? () => setChangingAccount(true) : undefined}
                    onClear={clearSelection}
                />
            )}
        </Authenticated>
    );
}
