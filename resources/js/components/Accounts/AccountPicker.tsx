import { MinusIcon, StackSimpleIcon, type Icon } from '@phosphor-icons/react';

import { Select, SelectContent, SelectItem, SelectSeparator, SelectTrigger, SelectValue } from '@/components/ui/select';
import { cn } from '@/lib/utils';
import KindTile from './KindTile';
import type { AccountSummary } from './types';

const ALL = 'all';
const NONE = 'none';

interface AccountPickerProps {
    id: string;
    accounts: AccountSummary[];
    // An account's id, null for "No account", undefined before anything is chosen (or "All accounts" with allLabel)
    value: number | null | undefined;
    onChange: (value: number | null | undefined) => void;
    placeholder?: string;
    // A first choice that clears it, for filters: "All accounts"
    allLabel?: string;
    // "No account" at the end; a transfer's sides leave it out
    allowNone?: boolean;
    className?: string;
}

// A quiet tile for the choices that aren't an account, so every row lines up with the ink ones
function QuietTile({ icon: TileIcon }: { icon: Icon }) {
    return (
        <span
            className="grid size-7 shrink-0 place-items-center rounded-lg bg-muted text-muted-foreground ring-1 ring-border ring-inset"
            aria-hidden="true"
        >
            <TileIcon size={14} weight="bold" />
        </span>
    );
}

// Pick an open account (its ink tile and name) or "No account"
export default function AccountPicker({
    id,
    accounts,
    value,
    onChange,
    placeholder = 'Choose an account',
    allLabel,
    allowNone = true,
    className,
}: AccountPickerProps) {
    const selected = value === undefined ? (allLabel ? ALL : '') : value === null ? NONE : String(value);

    return (
        <Select value={selected} onValueChange={(next) => onChange(next === ALL ? undefined : next === NONE ? null : Number(next))}>
            {/* With a choice, its tile sits close to the edge like a row's */}
            <SelectTrigger id={id} className={cn('h-10 w-full', selected !== '' && 'pl-1.5', className)}>
                <SelectValue placeholder={placeholder} />
            </SelectTrigger>
            <SelectContent>
                {allLabel && (
                    <>
                        <SelectItem value={ALL}>
                            <span className="flex min-w-0 items-center gap-2.5">
                                <QuietTile icon={StackSimpleIcon} />
                                {allLabel}
                            </span>
                        </SelectItem>
                        <SelectSeparator />
                    </>
                )}
                {accounts.map((account) => (
                    <SelectItem key={account.id} value={String(account.id)}>
                        <span className="flex min-w-0 items-center gap-2.5">
                            {/* The name says it; the kind's label would only be read before it */}
                            <span aria-hidden="true" className="contents">
                                <KindTile kind={account.kind} size="sm" />
                            </span>
                            <span className="truncate">{account.name}</span>
                        </span>
                    </SelectItem>
                ))}
                {allowNone && (
                    <>
                        {accounts.length > 0 && <SelectSeparator />}
                        <SelectItem value={NONE}>
                            <span className="flex min-w-0 items-center gap-2.5">
                                <QuietTile icon={MinusIcon} />
                                No account
                            </span>
                        </SelectItem>
                    </>
                )}
            </SelectContent>
        </Select>
    );
}
