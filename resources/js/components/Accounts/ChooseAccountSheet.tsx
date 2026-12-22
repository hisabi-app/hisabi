import { useState } from 'react';
import { PlusIcon } from '@phosphor-icons/react';

import { Sheet, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { newNumberDetail } from '@/components/Home/accountItems';
import type { NewNumber } from '@/components/Home/types';
import type { NavAccount } from '@/components/Shell/navigation';
import { amount } from '@/components/Wallet/format';
import { AccountRequestError, addAccountNumber } from '@/Api/accounts';
import { cn } from '@/lib/utils';
import AccountSheet from './AccountSheet';
import { signedAmount } from './format';
import KindTile from './KindTile';

interface ChooseAccountSheetProps {
    // The new number to place; the sheet is open while there is one
    number: NewNumber | null;
    accounts: NavAccount[];
    onClose: () => void;
    // The number is on an account now (an existing one or a new one), with its transactions
    onDone: () => void;
}

const row =
    '-mx-2 grid w-[calc(100%+1rem)] grid-cols-[36px_minmax(0,1fr)_auto] items-center gap-x-3 rounded-xl px-2 py-2.5 text-left transition-colors duration-150 hover:bg-secondary/60 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none disabled:pointer-events-none';

// Needs you → Choose account: which account a new card number is on. Picking one adds the number to it and moves
// that number's transactions without an account there; "New account" starts one with the number in it.
export default function ChooseAccountSheet({ number, accounts, onClose, onDone }: ChooseAccountSheetProps) {
    // Kept while the sheet slides out, and while a new account is being made
    const [shown, setShown] = useState<NewNumber | null>(number);
    const [wasOpen, setWasOpen] = useState(false);
    const [creating, setCreating] = useState(false);
    const [saving, setSaving] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);

    // Start fresh each time a number comes in
    if ((number !== null) !== wasOpen) {
        setWasOpen(number !== null);
        if (number) {
            setShown(number);
            setCreating(false);
            setError(null);
        }
    }

    const choose = (account: NavAccount) => {
        if (!shown || saving !== null) return;

        setSaving(account.id);
        setError(null);
        addAccountNumber(account.id, shown.number)
            .then(onDone)
            .catch((reason: unknown) => {
                const first = reason instanceof AccountRequestError ? Object.values(reason.errors as Record<string, string[]>)[0]?.[0] : null;
                setError(first ?? 'Couldn’t add the number. Try again.');
            })
            .finally(() => setSaving(null));
    };

    return (
        <>
            <Sheet open={number !== null && !creating} onOpenChange={(open) => !open && onClose()}>
                <SheetContent side="right" className="gap-0 overflow-y-auto p-0 sm:max-w-[400px]">
                    {shown && (
                        <div className="grid gap-4 p-5 pt-[18px]">
                            <div className="grid gap-1 pr-10">
                                <SheetTitle className="text-xl font-bold tracking-[-0.02em]">Card ending {shown.number}</SheetTitle>
                                <SheetDescription>{newNumberDetail(shown)}. Which account is it?</SheetDescription>
                            </div>

                            <div className="divide-y" aria-busy={saving !== null}>
                                {accounts.map((account, index) => (
                                    <div key={account.id}>
                                        <button
                                            type="button"
                                            onClick={() => choose(account)}
                                            disabled={saving !== null}
                                            className={cn(row, 'rise', saving !== null && saving !== account.id && 'opacity-50')}
                                            style={{ '--i': index } as React.CSSProperties}
                                        >
                                            <KindTile kind={account.kind} />
                                            <span className="truncate font-semibold">{account.name}</span>
                                            <span className="text-right text-sm font-semibold font-rounded tabular">
                                                {saving === account.id ? (
                                                    <span className="font-sans font-medium text-muted-foreground">Adding…</span>
                                                ) : account.is_debt ? (
                                                    <>
                                                        <span className="font-sans font-medium text-muted-foreground">Owed </span>
                                                        {amount(account.shown, 2)}
                                                    </>
                                                ) : (
                                                    signedAmount(account.shown, 2)
                                                )}
                                            </span>
                                        </button>
                                    </div>
                                ))}
                                <div>
                                    <button
                                        type="button"
                                        onClick={() => setCreating(true)}
                                        disabled={saving !== null}
                                        className={cn(row, 'rise', saving !== null && 'opacity-50')}
                                        style={{ '--i': accounts.length } as React.CSSProperties}
                                    >
                                        <span
                                            className="grid size-9 place-items-center rounded-[10px] bg-secondary text-foreground ring-1 ring-border ring-inset"
                                            aria-hidden="true"
                                        >
                                            <PlusIcon size={18} weight="bold" />
                                        </span>
                                        <span className="truncate font-semibold">New account</span>
                                    </button>
                                </div>
                            </div>

                            {error ? (
                                <p className="text-sm text-destructive">{error}</p>
                            ) : (
                                <p className="text-[12.5px] text-muted-foreground">
                                    Its transactions without an account move to the one you pick, and later SMS with {shown.number} land there too.
                                </p>
                            )}
                        </div>
                    )}
                </SheetContent>
            </Sheet>

            <AccountSheet
                open={number !== null && creating}
                account={null}
                numbers={shown ? [shown.number] : []}
                onClose={() => setCreating(false)}
                onSaved={() => {
                    setCreating(false);
                    onDone();
                }}
            />
        </>
    );
}
