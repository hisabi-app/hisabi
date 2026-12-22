import { useEffect, useRef, useState } from 'react';
import { ArrowsLeftRightIcon, CaretRightIcon, CheckIcon, EyeSlashIcon, HourglassIcon, PlusIcon, type Icon } from '@phosphor-icons/react';

import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Sheet, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { amount } from '@/components/Wallet/format';
import { accountError } from '@/Api/accounts';
import { moveBrandToAccount, previewMoveBrandToAccount } from '@/Api/brands';
import { cn } from '@/lib/utils';
import AccountPicker from './AccountPicker';
import AccountSheet from './AccountSheet';
import { countOf } from './format';
import KindTile from './KindTile';
import type { AccountKind, AccountSummary, MoveBrandGoal, MoveBrandPreview, MoveOther } from './types';

// A brand as the Brands page lists it
export interface MovableBrand {
    id: number;
    name: string;
    transactionsCount: number;
    category: { type: string } | null;
}

// Savings and investments are accounts now: a brand in one of those categories can move its transactions onto one
export const canMoveToAccount = (brand: MovableBrand): boolean =>
    brand.transactionsCount > 0 && (brand.category?.type === 'SAVINGS' || brand.category?.type === 'INVESTMENT');

// The kind of account the brand's money most likely sits in
const kindFor = (brand: MovableBrand | null): AccountKind => (brand?.category?.type === 'INVESTMENT' ? 'investment' : 'savings');

// Savings and investment accounts first (the brand's own kind first of the two), then the rest in the sidebar's order
export const moveTargets = <T extends { kind: AccountKind }>(accounts: T[], categoryType?: string | null): T[] => {
    const first: AccountKind[] = categoryType === 'INVESTMENT' ? ['investment', 'savings'] : ['savings', 'investment'];
    const rank = (account: T) => (first.includes(account.kind) ? first.indexOf(account.kind) : first.length);

    return [...accounts].sort((a, b) => rank(a) - rank(b));
};

// "Moves 97 transactions: 7,480.03 in, 1,200.00 out." (the app's currency)
export const movePreviewLine = (preview: MoveBrandPreview): string => {
    if (preview.count === 0) return 'There’s nothing to move.';

    const parts = [
        preview.into.count > 0 ? `${amount(preview.into.total, 2)} in` : null,
        preview.out_of.count > 0 ? `${amount(preview.out_of.total, 2)} out` : null,
    ].filter(Boolean);

    return `Moves ${countOf(preview.count, 'transaction', 'transactions')}${parts.length > 0 ? `: ${parts.join(', ')}` : ''}.`;
};

// "12 are on other accounts, which become the other side."
export const alreadyOnAccountsLine = (count: number): string | null => {
    if (count <= 0) return null;

    return count === 1
        ? '1 is on another account, which becomes the other side.'
        : `${amount(count)} are on other accounts, which become the other side.`;
};

// "Rainy fund will track Rainy day." / "Rainy fund will count less.": one line per goal over the brand's category
export const goalLines = (goals: MoveBrandGoal[], accountName: string): string[] =>
    goals.map((goal) => (goal.becomes === 'account' ? `${goal.name} will track ${accountName}.` : `${goal.name} will count less.`));

type Side = 'account' | 'untracked' | 'waiting';

const SIDES: { value: Side; label: string; hint?: string; icon: Icon }[] = [
    { value: 'account', label: 'From an account', icon: ArrowsLeftRightIcon },
    // A long history left waiting would flood Needs you, one question per transaction
    { value: 'untracked', label: 'An account I don’t track', hint: 'Recommended for history', icon: EyeSlashIcon },
    { value: 'waiting', label: 'Find it later', hint: 'Each one waits in Needs you', icon: HourglassIcon },
];

const row =
    '-mx-2 grid w-[calc(100%+1rem)] grid-cols-[36px_minmax(0,1fr)_auto] items-center gap-x-3 rounded-xl px-2 py-2.5 text-left transition-colors duration-150 hover:bg-secondary/60 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none disabled:pointer-events-none';

// The choices that aren't one of your accounts sit on a quiet tile
function QuietTile({ icon: TileIcon }: { icon: Icon }) {
    return (
        <span className="grid size-9 place-items-center rounded-[10px] bg-secondary text-foreground ring-1 ring-border ring-inset" aria-hidden="true">
            <TileIcon size={18} weight="bold" />
        </span>
    );
}

interface MoveBrandSheetProps {
    // The brand to move; the sheet is open while there is one
    brand: MovableBrand | null;
    // The open accounts
    accounts: AccountSummary[];
    onClose: () => void;
    // Its transactions are transfers on the account now
    onMoved: (result: { moved: number; account: AccountSummary }) => void;
    // An account was added on the way (the move may still be cancelled)
    onAccountAdded?: () => void;
}

// Brands → Move to an account: a Savings or Investment brand's transactions become transfers on the account picked (money
// put in, money taken out), each with its other side: one of your accounts, one you don't track, or left to find later.
// Nothing moves until the button says how many.
export default function MoveBrandSheet({ brand, accounts, onClose, onMoved, onAccountAdded }: MoveBrandSheetProps) {
    // Kept while the sheet slides out, and while a new account is being made
    const [shown, setShown] = useState<MovableBrand | null>(brand);
    const [wasOpen, setWasOpen] = useState(false);
    const [target, setTarget] = useState<AccountSummary | null>(null);
    const [creating, setCreating] = useState(false);
    const [side, setSide] = useState<Side>('untracked');
    const [otherAccountId, setOtherAccountId] = useState<number | undefined>(undefined);
    const [preview, setPreview] = useState<{ key: string; accountId: number; data: MoveBrandPreview } | null>(null);
    const [previewFailed, setPreviewFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);
    // Kept after it's done, so nothing else can be picked while the sheet closes
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const sideButtons = useRef<(HTMLButtonElement | null)[]>([]);

    // Start fresh each time a brand comes in
    if ((brand !== null) !== wasOpen) {
        setWasOpen(brand !== null);
        if (brand) {
            setShown(brand);
            setTarget(null);
            setCreating(false);
            setSide('untracked');
            setOtherAccountId(undefined);
            setPreview(null);
            setPreviewFailed(false);
            setSaving(false);
            setError(null);
        }
    }

    const open = brand !== null;
    const other: MoveOther | null = side === 'account' ? (otherAccountId ?? null) : side;
    const key = shown && target && other !== null ? `${shown.id}:${target.id}:${other}` : null;

    useEffect(() => {
        if (!open || !shown || !target || other === null || key === null) return;

        let cancelled = false;
        setPreviewFailed(false);
        previewMoveBrandToAccount(shown.id, target.id, other)
            .then((data: MoveBrandPreview) => !cancelled && setPreview({ key, accountId: target.id, data }))
            .catch(() => !cancelled && setPreviewFailed(true));

        return () => {
            cancelled = true;
        };
    }, [open, shown, target, other, key, attempt]);

    // The counts don't depend on the other side, so the last preview for this account stays up while the next loads;
    // the button waits for the one that matches what's picked
    const current = preview && preview.key === key ? preview.data : null;
    const lines = preview && target && preview.accountId === target.id ? preview.data : null;
    const ready = current !== null && current.count > 0 && !saving;

    const pickTarget = (account: AccountSummary) => {
        setTarget(account);
        setError(null);
        if (otherAccountId === account.id) setOtherAccountId(undefined);
    };

    const pickSide = (value: Side) => {
        setSide(value);
        setError(null);
    };

    // Arrow keys move the choice, as in any radio group (not the account picker's, which sits inside it)
    const onSideKey = (event: React.KeyboardEvent) => {
        const step = event.key === 'ArrowDown' || event.key === 'ArrowRight' ? 1 : event.key === 'ArrowUp' || event.key === 'ArrowLeft' ? -1 : 0;
        if (step === 0 || !sideButtons.current.includes(event.target as HTMLButtonElement)) return;

        event.preventDefault();
        const index = SIDES.findIndex((choice) => choice.value === side);
        const next = (index + step + SIDES.length) % SIDES.length;
        pickSide(SIDES[next].value);
        sideButtons.current[next]?.focus();
    };

    const move = () => {
        if (!shown || !target || other === null || !ready) return;

        setSaving(true);
        setError(null);
        moveBrandToAccount(shown.id, target.id, other)
            .then(onMoved)
            .catch((reason: unknown) => {
                setError(accountError(reason, 'Couldn’t move them. Try again.'));
                setSaving(false);
            });
    };

    const targets = moveTargets(accounts, shown?.category?.type);
    const otherAccounts = accounts.filter((account) => account.id !== target?.id);
    const already = lines ? alreadyOnAccountsLine(lines.already_on_accounts) : null;
    const goalMessages = lines && target ? goalLines(lines.goals, target.name) : [];
    const title = shown ? `Move ${shown.name} to an account` : 'Move to an account';

    return (
        <>
            <Sheet open={open && !creating} onOpenChange={(isOpen) => !isOpen && onClose()}>
                <SheetContent side="right" className="gap-0 overflow-y-auto p-0 sm:max-w-[420px]">
                    {shown && !target && (
                        <div className="grid gap-4 p-5 pt-[18px]">
                            <div className="grid gap-1 pr-10">
                                <SheetTitle className="text-xl font-bold tracking-[-0.02em]">{title}</SheetTitle>
                                <SheetDescription>
                                    Its {countOf(shown.transactionsCount, 'transaction becomes a transfer', 'transactions become transfers')} on an
                                    account. Which one?
                                </SheetDescription>
                            </div>

                            <div className="divide-y">
                                {targets.map((account, index) => (
                                    <div key={account.id}>
                                        <button
                                            type="button"
                                            onClick={() => pickTarget(account)}
                                            className={cn(row, 'rise')}
                                            style={{ '--i': index } as React.CSSProperties}
                                        >
                                            {/* The name says it; the kind's label would only be read before it */}
                                            <span aria-hidden="true" className="contents">
                                                <KindTile kind={account.kind} />
                                            </span>
                                            <span className="truncate font-semibold">{account.name}</span>
                                            <CaretRightIcon size={14} weight="bold" className="text-muted-foreground" aria-hidden="true" />
                                        </button>
                                    </div>
                                ))}
                                <div>
                                    <button
                                        type="button"
                                        onClick={() => setCreating(true)}
                                        className={cn(row, 'rise')}
                                        style={{ '--i': targets.length } as React.CSSProperties}
                                    >
                                        <QuietTile icon={PlusIcon} />
                                        <span className="truncate font-semibold">New account</span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    )}

                    {shown && target && (
                        <div className="flex flex-1 flex-col gap-5 p-5 pt-[18px]">
                            <div className="grid gap-1 pr-10">
                                <SheetTitle className="text-xl font-bold tracking-[-0.02em]">{title}</SheetTitle>
                                <SheetDescription className="sr-only">Its transactions become transfers on {target.name}.</SheetDescription>
                            </div>

                            <div className="flex items-center gap-2.5">
                                <span aria-hidden="true" className="contents">
                                    <KindTile kind={target.kind} size="sm" />
                                </span>
                                <span className="min-w-0 truncate font-semibold">{target.name}</span>
                                <button
                                    type="button"
                                    onClick={() => setTarget(null)}
                                    disabled={saving}
                                    aria-label="Change account"
                                    className="ml-auto text-[13px] font-semibold text-muted-foreground hover:text-foreground"
                                >
                                    Change
                                </button>
                            </div>

                            <div className="grid gap-1">
                                <span id="move-side" className="text-sm font-medium">
                                    The other side
                                </span>
                                <div role="radiogroup" aria-labelledby="move-side" onKeyDown={onSideKey} className="divide-y">
                                    {SIDES.map((choice, index) => {
                                        const chosen = side === choice.value;

                                        return (
                                            <div key={choice.value}>
                                                <button
                                                    ref={(element) => {
                                                        sideButtons.current[index] = element;
                                                    }}
                                                    type="button"
                                                    role="radio"
                                                    aria-checked={chosen}
                                                    aria-label={choice.label}
                                                    aria-describedby={choice.hint ? `move-side-${choice.value}` : undefined}
                                                    tabIndex={chosen ? 0 : -1}
                                                    disabled={saving}
                                                    onClick={() => pickSide(choice.value)}
                                                    className={row}
                                                >
                                                    <QuietTile icon={choice.icon} />
                                                    <span className="grid min-w-0">
                                                        <span className="truncate font-semibold">{choice.label}</span>
                                                        {choice.hint && (
                                                            <span id={`move-side-${choice.value}`} className="text-[12.5px] text-muted-foreground">
                                                                {choice.hint}
                                                            </span>
                                                        )}
                                                    </span>
                                                    <span
                                                        aria-hidden="true"
                                                        className={cn(
                                                            'grid size-5 place-items-center rounded-full transition-colors duration-150',
                                                            chosen
                                                                ? 'bg-primary text-primary-foreground'
                                                                : 'ring-[1.5px] ring-muted-foreground/35 ring-inset',
                                                        )}
                                                    >
                                                        {chosen && <CheckIcon size={12} weight="bold" />}
                                                    </span>
                                                </button>
                                                {choice.value === 'account' && chosen && (
                                                    <div className="pb-3 pl-12">
                                                        <Label htmlFor="move-other-account" className="sr-only">
                                                            Which account
                                                        </Label>
                                                        <AccountPicker
                                                            id="move-other-account"
                                                            accounts={otherAccounts}
                                                            value={otherAccountId}
                                                            onChange={(value) => setOtherAccountId(value ?? undefined)}
                                                            allowNone={false}
                                                            placeholder="Which account?"
                                                        />
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="grid gap-1" aria-live="polite">
                                {previewFailed ? (
                                    <div className="flex items-center gap-2 text-sm text-muted-foreground">
                                        <span>Couldn’t check what moves.</span>
                                        <Button type="button" variant="outline" size="sm" onClick={() => setAttempt((count) => count + 1)}>
                                            Try again
                                        </Button>
                                    </div>
                                ) : lines ? (
                                    <>
                                        <p className="text-[15px] font-medium tabular">{movePreviewLine(lines)}</p>
                                        {already && <p className="text-sm text-muted-foreground">{already}</p>}
                                        {lines.goals.map((goal, index) => (
                                            <p key={goal.id} className="text-sm text-muted-foreground">
                                                {goalMessages[index]}
                                            </p>
                                        ))}
                                    </>
                                ) : (
                                    other !== null && <Skeleton className="h-5 w-64 max-w-full" />
                                )}
                            </div>

                            {error && <p className="text-sm text-destructive">{error}</p>}

                            <div className="mt-auto flex justify-end gap-2 pt-2">
                                <Button type="button" variant="ghost" onClick={onClose}>
                                    Cancel
                                </Button>
                                <Button type="button" onClick={move} disabled={!ready}>
                                    {saving
                                        ? 'Moving…'
                                        : lines && lines.count > 0
                                          ? `Move ${countOf(lines.count, 'transaction', 'transactions')}`
                                          : 'Move them'}
                                </Button>
                            </div>
                        </div>
                    )}
                </SheetContent>
            </Sheet>

            <AccountSheet
                open={open && creating}
                account={null}
                kind={kindFor(shown)}
                onClose={() => setCreating(false)}
                onSaved={(account) => {
                    setCreating(false);
                    pickTarget(account);
                    onAccountAdded?.();
                }}
            />
        </>
    );
}
