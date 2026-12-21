import { useEffect, useState } from 'react';
import { format } from 'date-fns';

import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { closeAccount, deleteAccount } from '@/Api/accounts';
import { deleteSummary } from './format';
import type { Account, AccountDetail } from './types';

// The owner's own day, which the server's clock may not agree with
const today = () => format(new Date(), 'yyyy-MM-dd');

interface CloseAccountProps {
    open: boolean;
    account: Account;
    onClose: () => void;
    onClosed: () => void;
}

// Closing asks for the day: the account stays in history (and keeps its numbers), it just stops counting from then
export function CloseAccount({ open, account, onClose, onClosed }: CloseAccountProps) {
    const [on, setOn] = useState(today);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(false);

    useEffect(() => {
        if (!open) return;

        setOn(today());
        setError(false);
    }, [open]);

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        if (saving || on === '') return;

        setSaving(true);
        setError(false);
        closeAccount(account.id, on)
            .then(onClosed)
            .catch(() => setError(true))
            .finally(() => setSaving(false));
    };

    return (
        <Dialog open={open} onOpenChange={(isOpen) => !isOpen && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Close {account.name}?</DialogTitle>
                    <DialogDescription>
                        It leaves the sidebar and your net worth from that day. Its history stays, and a late SMS still finds it.
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="grid gap-5">
                    <div className="grid gap-2">
                        <Label htmlFor="close-on">Closed on</Label>
                        <Input id="close-on" type="date" value={on} max={today()} onChange={(event) => setOn(event.target.value)} />
                    </div>

                    {error && <p className="text-sm text-destructive">Couldn’t close the account. Try again.</p>}

                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={saving || on === ''}>
                            {saving ? 'Closing…' : 'Close account'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

interface DeleteAccountProps {
    open: boolean;
    detail: AccountDetail;
    onClose: () => void;
    onDeleted: () => void;
}

// Deleting never takes transactions with it: they lose their account and Needs you lists them
export function DeleteAccount({ open, detail, onClose, onDeleted }: DeleteAccountProps) {
    const [deleting, setDeleting] = useState(false);
    const [error, setError] = useState(false);

    useEffect(() => {
        if (open) setError(false);
    }, [open]);

    const confirm = () => {
        setDeleting(true);
        setError(false);
        deleteAccount(detail.account.id)
            .then(onDeleted)
            .catch(() => {
                setError(true);
                setDeleting(false);
            });
    };

    return (
        <Dialog open={open} onOpenChange={(isOpen) => !isOpen && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Delete {detail.account.name}?</DialogTitle>
                    <DialogDescription>{deleteSummary(detail.counts)} This can’t be undone.</DialogDescription>
                </DialogHeader>

                {error && <p className="text-sm text-destructive">Couldn’t delete the account. Try again.</p>}

                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button variant="destructive" onClick={confirm} disabled={deleting}>
                        {deleting ? 'Deleting…' : 'Delete account'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
