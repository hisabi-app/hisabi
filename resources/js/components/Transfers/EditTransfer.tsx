import { useRef, useState } from 'react';
import { format } from 'date-fns';

import AccountPicker from '@/components/Accounts/AccountPicker';
import { useOpenAccounts } from '@/components/Accounts/useOpenAccounts';
import { accountChoices, needsReceived, toChoices } from '@/components/Domain/addByHand';
import { useReceived } from '@/components/Domain/useReceived';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { mainCurrency, toAmount } from '@/components/Wallet/format';
import { deleteTransfer, transferError, unlinkTransfer, updateTransfer } from '@/Api/transfers';
import { deleteHint, hasBothSides, transferSummary, unlinkHint } from './format';
import type { TransferLeg } from './types';

// The owner's own clock, which the server's may not agree with
const today = () => format(new Date(), 'yyyy-MM-dd');
const now = () => format(new Date(), 'HH:mm:ss');

// A side the app doesn't know can't be picked here: it stays one-sided
function UntrackedSide({ id }: { id: string }) {
    return (
        <p id={id} className="mt-1 flex h-10 items-center rounded-xl px-3 text-sm text-muted-foreground ring-1 ring-border ring-inset">
            An account you don’t track
        </p>
    );
}

type Busy = 'save' | 'unlink' | 'delete' | null;

// A transfer opens as one thing: From, To, the amount, the day and the note, saved on both legs. Unlink keeps both
// as ordinary transactions; Delete removes both after a confirmation that says so.
export default function EditTransfer({ leg, onDone }: { leg: TransferLeg; onDone: () => void }) {
    const { accounts } = useOpenAccounts();
    const { transfer } = leg;
    // A side with a leg needs a picker (even one with no account yet, e.g. a pasted card payment); only a side
    // with no leg at all is untracked by design
    const hasFrom = transfer.out_transaction_id !== null;
    const hasTo = transfer.in_transaction_id !== null;
    const startDay = leg.created_at.slice(0, 10);
    const [fromId, setFromId] = useState<number | undefined>(transfer.from?.id);
    const [toId, setToId] = useState<number | undefined>(transfer.to?.id);
    const [amount, setAmount] = useState(String(Math.abs(toAmount(transfer.amount))));
    const [createdAt, setCreatedAt] = useState(startDay);
    const [note, setNote] = useState(leg.note ?? '');
    const [busy, setBusy] = useState<Busy>(null);
    const [error, setError] = useState<string | null>(null);
    const [confirming, setConfirming] = useState(false);
    const [deleteError, setDeleteError] = useState<string | null>(null);
    const cancelRef = useRef<HTMLButtonElement>(null);

    // Its own accounts stay pickable after they're closed; To never offers From's
    const fromChoices = accountChoices(accounts, transfer.from);
    const toList = toChoices(accountChoices(accounts, transfer.to), fromId);
    // Every account either side can be on, closed ones included, for their currencies
    const known = accountChoices(fromChoices, transfer.to);
    // Between two currencies, what arrived: a saved one keeps its own figure, a new pair starts at today's rate
    const received = useReceived(
        known,
        fromId,
        toId,
        amount,
        transfer.received_amount != null && hasFrom && hasTo && needsReceived(known, transfer.from?.id, transfer.to?.id, mainCurrency())
            ? String(Math.abs(toAmount(transfer.received_amount)))
            : undefined,
    );
    const askReceived = hasFrom && hasTo && received.ask;
    const currencyOf = (id: number | undefined) => known.find((account) => account.id === id)?.currency ?? mainCurrency();
    const ready =
        Number(amount) > 0 &&
        createdAt !== '' &&
        (!hasFrom || fromId !== undefined) &&
        (!hasTo || toId !== undefined) &&
        (!hasFrom || !hasTo || fromId !== toId) &&
        (!askReceived || Number(received.value) > 0);

    const chooseFrom = (value: number | null | undefined) => {
        setFromId(value ?? undefined);
        if (value != null && value === toId) setToId(undefined);
    };

    const save = (event: React.FormEvent) => {
        event.preventDefault();
        if (!ready || busy !== null || transfer.id === null) return;

        setBusy('save');
        setError(null);
        updateTransfer(transfer.id, {
            // An untracked side stays untracked
            from_account_id: hasFrom ? (fromId ?? null) : null,
            to_account_id: hasTo ? (toId ?? null) : null,
            amount: Number(amount),
            ...(askReceived ? { received_amount: Number(received.value) } : {}),
            created_at: createdAt,
            // A day left as it is keeps its time; changed to today it sits at this moment (B6)
            ...(createdAt !== startDay && createdAt === today() ? { time: now() } : {}),
            note,
        })
            .then(onDone)
            .catch((reason: unknown) => {
                setError(transferError(reason, 'Couldn’t save the transfer. Try again.'));
                setBusy(null);
            });
    };

    const unlink = () => {
        if (busy !== null || transfer.id === null) return;

        setBusy('unlink');
        setError(null);
        unlinkTransfer(transfer.id)
            .then(onDone)
            .catch((reason: unknown) => {
                setError(transferError(reason, 'Couldn’t unlink it. Try again.'));
                setBusy(null);
            });
    };

    const remove = () => {
        if (busy !== null || transfer.id === null) return;

        setBusy('delete');
        setDeleteError(null);
        deleteTransfer(transfer.id)
            .then(() => {
                setConfirming(false);
                onDone();
            })
            .catch((reason: unknown) => {
                setDeleteError(transferError(reason, 'Couldn’t delete the transfer. Try again.'));
                setBusy(null);
            });
    };

    return (
        <>
            <form onSubmit={save} className="grid gap-4 p-5 pt-[18px]">
                <div className="grid gap-1 pr-10">
                    <SheetTitle className="text-xl font-bold tracking-[-0.02em]">{transfer.label}</SheetTitle>
                    <SheetDescription>{transferSummary(leg)}</SheetDescription>
                </div>

                <div>
                    <Label htmlFor="transfer-from">From</Label>
                    {hasFrom ? (
                        <AccountPicker
                            id="transfer-from"
                            accounts={fromChoices}
                            value={fromId}
                            onChange={chooseFrom}
                            allowNone={false}
                            className="mt-1"
                        />
                    ) : (
                        <UntrackedSide id="transfer-from" />
                    )}
                </div>

                <div>
                    <Label htmlFor="transfer-to">To</Label>
                    {hasTo ? (
                        <AccountPicker
                            id="transfer-to"
                            accounts={toList}
                            value={toId}
                            onChange={(value) => setToId(value ?? undefined)}
                            allowNone={false}
                            className="mt-1"
                        />
                    ) : (
                        <UntrackedSide id="transfer-to" />
                    )}
                </div>

                <div>
                    <Label htmlFor="transfer-amount">{`Amount (${currencyOf(fromId)})`}</Label>
                    <Input
                        id="transfer-amount"
                        type="number"
                        inputMode="decimal"
                        min={0}
                        step="any"
                        value={amount}
                        className="mt-1 font-rounded tabular"
                        onChange={(event) => setAmount(event.target.value)}
                    />
                </div>

                {askReceived && (
                    <div>
                        <Label htmlFor="transfer-received">{`Received (${currencyOf(toId)})`}</Label>
                        <Input
                            id="transfer-received"
                            type="number"
                            inputMode="decimal"
                            min={0}
                            step="any"
                            value={received.value}
                            className="mt-1 font-rounded tabular"
                            onChange={(event) => received.set(event.target.value)}
                        />
                        {received.atRate && <p className="mt-1 text-[12.5px] text-muted-foreground">At today’s rate. Change it to what arrived.</p>}
                    </div>
                )}

                <div>
                    <Label htmlFor="transfer-date">Date</Label>
                    <Input id="transfer-date" type="date" value={createdAt} className="mt-1" onChange={(event) => setCreatedAt(event.target.value)} />
                </div>

                <div>
                    <Label htmlFor="transfer-note">Note (optional)</Label>
                    <Input id="transfer-note" type="text" value={note} className="mt-1" onChange={(event) => setNote(event.target.value)} />
                </div>

                {error && <p className="text-[12.5px] text-destructive">{error}</p>}

                <div className="flex justify-end">
                    <Button type="submit" disabled={!ready || busy !== null}>
                        {busy === 'save' ? 'Saving…' : 'Save'}
                    </Button>
                </div>

                <div className="grid gap-3 border-t pt-4">
                    <div className="flex items-center justify-between gap-3">
                        <p className="text-[12.5px] text-muted-foreground">{unlinkHint(transfer)}</p>
                        <Button type="button" variant="secondary" onClick={unlink} disabled={busy !== null}>
                            {busy === 'unlink' ? 'Unlinking…' : 'Unlink'}
                        </Button>
                    </div>
                    <div className="flex items-center justify-between gap-3">
                        <p className="text-[12.5px] text-muted-foreground">
                            {hasBothSides(transfer) ? 'Removes both sides.' : 'Removes its transaction.'}
                        </p>
                        <Button
                            type="button"
                            variant="secondary"
                            className="text-destructive"
                            onClick={() => {
                                setDeleteError(null);
                                setConfirming(true);
                            }}
                            disabled={busy !== null}
                        >
                            Delete
                        </Button>
                    </div>
                </div>
            </form>

            {/* Outside the form, and Cancel takes the focus: Enter never deletes */}
            <Dialog open={confirming} onOpenChange={(open) => !open && busy !== 'delete' && setConfirming(false)}>
                <DialogContent
                    className="sm:max-w-md"
                    onOpenAutoFocus={(event) => {
                        event.preventDefault();
                        cancelRef.current?.focus();
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Delete this transfer?</DialogTitle>
                        <DialogDescription>{deleteHint(leg)}</DialogDescription>
                    </DialogHeader>

                    {deleteError && <p className="text-sm text-destructive">{deleteError}</p>}

                    <DialogFooter>
                        <Button ref={cancelRef} type="button" variant="ghost" onClick={() => setConfirming(false)} disabled={busy === 'delete'}>
                            Cancel
                        </Button>
                        <Button type="button" variant="destructive" onClick={remove} disabled={busy !== null}>
                            {busy === 'delete' ? 'Deleting…' : 'Delete transfer'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
