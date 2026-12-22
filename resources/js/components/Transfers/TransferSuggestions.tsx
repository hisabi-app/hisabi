import { useEffect, useRef, useState } from 'react';
import { CheckIcon } from '@phosphor-icons/react';

import { accountsChanged } from '@/components/Accounts/refresh';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { amount, toAmount } from '@/components/Wallet/format';
import { dismissTransfer, linkTransfer, transferError } from '@/Api/transfers';
import { cn } from '@/lib/utils';
import { pairDays, pairKey, pairTitle } from './format';
import TransferTile from './TransferTile';
import type { TransferPair } from './types';

type Outcome = 'linked' | 'dismissed';

// How long a checked pair stays: the button turns into a check, the row slides out, then the list closes the gap
const LEAVE_MS = 700;

interface TransferSuggestionsProps {
    // The pairs Needs you suggested; the sheet is open while there are some
    pairs: TransferPair[] | null;
    onClose: () => void;
    // After each Link or Not a transfer. By default open pages reload (the home's item counts down), with the sidebar's balances.
    onChanged?: () => void;
}

// Needs you → Check: each pair that looks like one transfer, with Link and Not a transfer. A checked pair finishes like a
// Needs you item and goes; once every pair is checked the sheet says so.
export default function TransferSuggestions({ pairs, onClose, onChanged = accountsChanged }: TransferSuggestionsProps) {
    // The pairs as they were when the sheet opened, so a reload behind it never moves rows under the pointer
    const [shown, setShown] = useState<TransferPair[]>(pairs ?? []);
    const [wasOpen, setWasOpen] = useState(false);
    const [outcomes, setOutcomes] = useState<Record<string, Outcome>>({});
    const [gone, setGone] = useState<string[]>([]);
    const [busy, setBusy] = useState<{ key: string; outcome: Outcome } | null>(null);
    const [failed, setFailed] = useState<{ key: string; message: string } | null>(null);
    const timers = useRef<number[]>([]);

    // Start fresh each time it opens
    if ((pairs !== null) !== wasOpen) {
        setWasOpen(pairs !== null);
        if (pairs !== null) {
            setShown(pairs);
            setOutcomes({});
            setGone([]);
            setBusy(null);
            setFailed(null);
        }
    }

    useEffect(() => () => timers.current.forEach((timer) => window.clearTimeout(timer)), []);

    const check = (pair: TransferPair, outcome: Outcome) => {
        const key = pairKey(pair);
        if (busy !== null || outcomes[key]) return;

        setBusy({ key, outcome });
        setFailed(null);
        (outcome === 'linked' ? linkTransfer(pair.out.id, pair.in.id) : dismissTransfer(pair.out.id, pair.in.id))
            .then(() => {
                setOutcomes((current) => ({ ...current, [key]: outcome }));
                timers.current.push(window.setTimeout(() => setGone((current) => [...current, key]), LEAVE_MS));
                onChanged();
            })
            .catch((reason: unknown) =>
                setFailed({
                    key,
                    message: transferError(reason, outcome === 'linked' ? 'Couldn’t link them. Try again.' : 'Couldn’t save that. Try again.'),
                }),
            )
            .finally(() => setBusy(null));
    };

    const remaining = shown.filter((pair) => !gone.includes(pairKey(pair)));

    return (
        <Sheet open={pairs !== null} onOpenChange={(open) => !open && onClose()}>
            <SheetContent side="right" className="gap-0 overflow-y-auto p-0 sm:max-w-[400px]">
                <div className="grid gap-4 p-5 pt-[18px]">
                    <div className="grid gap-1 pr-10">
                        <SheetTitle className="text-xl font-bold tracking-[-0.02em]">Check these transfers</SheetTitle>
                        <SheetDescription>
                            The same amount left one account and reached another. Linked, it’s a transfer: never spending or income.
                        </SheetDescription>
                    </div>

                    {remaining.length === 0 ? (
                        <div className="rise grid justify-items-start gap-3">
                            <p className="flex items-center gap-2.5 font-semibold">
                                <span className="grid size-6 place-items-center rounded-full bg-success text-white">
                                    <CheckIcon size={14} weight="bold" aria-hidden="true" />
                                </span>
                                All checked
                            </p>
                            <Button onClick={onClose}>Done</Button>
                        </div>
                    ) : (
                        <div>
                            {remaining.map((pair, index) => {
                                const key = pairKey(pair);
                                const outcome = outcomes[key];

                                return (
                                    <div
                                        key={key}
                                        className={cn(
                                            'grid transition-[grid-template-rows,opacity] duration-300 ease-out-quint',
                                            outcome ? 'grid-rows-[0fr] opacity-0 delay-300' : 'grid-rows-[1fr]',
                                        )}
                                    >
                                        <div className="min-h-0 overflow-hidden">
                                            <div
                                                className={cn(
                                                    'grid grid-cols-[36px_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2.5 py-3 transition-transform duration-300 ease-out-quint motion-reduce:transition-none',
                                                    index > 0 && 'border-t',
                                                    outcome && 'translate-x-3.5 delay-300 motion-reduce:translate-x-0',
                                                )}
                                            >
                                                <TransferTile className="row-span-2" />
                                                <p className="truncate font-semibold">{pairTitle(pair)}</p>
                                                <p className="col-start-3 row-span-2 row-start-1 text-right text-sm font-semibold text-muted-foreground font-rounded tabular">
                                                    {amount(Math.abs(toAmount(pair.out.amount)), 2)}
                                                </p>
                                                <p className="col-start-2 truncate text-[12.5px] text-muted-foreground">{pairDays(pair)}</p>

                                                <div className="col-span-3 flex items-center justify-end gap-2">
                                                    {outcome ? (
                                                        <span className="inline-flex h-8 items-center gap-1.5 rounded-full bg-success px-3 text-sm font-semibold text-white">
                                                            <CheckIcon size={13} weight="bold" aria-hidden="true" />
                                                            {outcome === 'linked' ? 'Linked' : 'Not a transfer'}
                                                        </span>
                                                    ) : (
                                                        <>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="secondary"
                                                                onClick={() => check(pair, 'dismissed')}
                                                                disabled={busy !== null}
                                                            >
                                                                {busy?.key === key && busy.outcome === 'dismissed' ? 'Saving…' : 'Not a transfer'}
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                onClick={() => check(pair, 'linked')}
                                                                disabled={busy !== null}
                                                            >
                                                                {busy?.key === key && busy.outcome === 'linked' ? 'Linking…' : 'Link'}
                                                            </Button>
                                                        </>
                                                    )}
                                                </div>
                                                {failed?.key === key && <p className="col-span-3 text-[12.5px] text-destructive">{failed.message}</p>}
                                            </div>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}
