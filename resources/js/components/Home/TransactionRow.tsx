import { Link } from '@inertiajs/react';

import Tile from '@/components/Wallet/Tile';
import { cn } from '@/lib/utils';
import { isMoneyIn, rowAmount, rowLine } from '@/Utils/transactions';
import { shortDate } from './dates';
import type { Transaction } from './types';

interface TransactionRowProps {
    transaction: Transaction;
    // Shown under the brand instead of the category, e.g. inside a category's own detail
    hideCategory?: boolean;
    onChooseCategory?: () => void;
}

// "Groceries · Everyday · 3 Dec": the category (or the link that asks for one), the account it's on, and the day
export default function TransactionRow({ transaction, hideCategory, onChooseCategory }: TransactionRowProps) {
    const category = transaction.brand.category;
    const moneyIn = isMoneyIn(transaction);
    const rest = rowLine(transaction.account?.name, shortDate(transaction.created_at));

    let lead: React.ReactNode = null;
    if (transaction.brand.id === null && !hideCategory) {
        // Its brand was deleted: the Transactions page lists these to pick one
        lead = (
            <Link href="/transactions?brand=none" className="font-semibold text-info hover:underline">
                Choose a brand
            </Link>
        );
    } else if (!hideCategory && category) {
        lead = category.name;
    } else if (!hideCategory && onChooseCategory) {
        lead = (
            <button type="button" onClick={onChooseCategory} className="font-semibold text-info hover:underline">
                Choose a category
            </button>
        );
    }

    return (
        <div className="grid grid-cols-[36px_minmax(0,1fr)_auto] items-center gap-x-3 py-2.5">
            <Tile color={category?.color} icon={category?.icon} className="row-span-2" label={category?.name ?? 'No category'} />
            <p className="truncate font-semibold">{transaction.brand.name}</p>
            <p className="col-start-2 truncate text-[12.5px] text-muted-foreground">
                {lead}
                {lead ? ` · ${rest}` : rest}
            </p>
            <p className={cn('col-start-3 row-span-2 row-start-1 text-right text-sm font-semibold font-rounded tabular', moneyIn && 'text-success')}>
                {rowAmount(transaction)}
            </p>
        </div>
    );
}
