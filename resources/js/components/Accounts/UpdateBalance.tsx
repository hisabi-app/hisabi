import { useEffect, useState } from 'react';
import { format } from 'date-fns';

import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { addBalanceCheck, AccountRequestError } from '@/Api/accounts';
import { balanceWord } from './kinds';
import type { Account } from './types';

// The owner's own day, which the server's clock may not agree with
const today = () => format(new Date(), 'yyyy-MM-dd');
const now = () => format(new Date(), 'HH:mm:ss');

const DESCRIPTIONS = {
    Balance: 'What your bank shows on that day. Transactions move it from there.',
    Owed: 'What the bank says you owe on that day. Transactions move it from there.',
    Value: 'What it’s worth on that day. Money in and out moves it from there.',
};

interface UpdateBalanceProps {
    open: boolean;
    account: Account;
    onClose: () => void;
    onSaved: (account: Account) => void;
}

// What the bank says on a day, typed in: the balance is worked out from it
export default function UpdateBalance({ open, account, onClose, onSaved }: UpdateBalanceProps) {
    const [balance, setBalance] = useState('');
    const [on, setOn] = useState(today);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const word = balanceWord(account.kind);

    useEffect(() => {
        if (!open) return;

        setBalance('');
        setOn(today());
        setError(null);
    }, [open]);

    const valid = balance.trim() !== '' && Number.isFinite(Number(balance)) && on !== '' && on <= today();

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        if (!valid || saving) return;

        setSaving(true);
        setError(null);
        // Typed for today: sits at this moment, not the day's end, so a later transaction the same day still counts
        addBalanceCheck(account.id, { balance: Number(balance), on, time: on === today() ? now() : undefined })
            .then((result: { account: Account }) => onSaved(result.account))
            .catch((reason: unknown) => {
                const first = reason instanceof AccountRequestError ? Object.values(reason.errors as Record<string, string[]>)[0]?.[0] : null;
                setError(first ?? 'Couldn’t save the balance. Try again.');
            })
            .finally(() => setSaving(false));
    };

    return (
        <Dialog open={open} onOpenChange={(isOpen) => !isOpen && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Update balance</DialogTitle>
                    <DialogDescription>{DESCRIPTIONS[word]}</DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="grid gap-5">
                    <div className="grid grid-cols-[minmax(0,1fr)_auto] gap-3">
                        <div className="grid gap-2">
                            <Label htmlFor="check-balance">{`${word} (${account.currency})`}</Label>
                            <Input
                                id="check-balance"
                                type="number"
                                inputMode="decimal"
                                step="any"
                                autoFocus
                                className="font-rounded tabular"
                                value={balance}
                                onChange={(event) => setBalance(event.target.value)}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="check-on">Date</Label>
                            <Input id="check-on" type="date" value={on} max={today()} onChange={(event) => setOn(event.target.value)} />
                        </div>
                    </div>

                    {error && <p className="text-sm text-destructive">{error}</p>}

                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={!valid || saving}>
                            {saving ? 'Saving…' : 'Save'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
