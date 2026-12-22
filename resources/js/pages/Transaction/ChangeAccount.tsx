import { useEffect, useState } from 'react';

import { changeTransactionsAccount } from '@/Api';
import AccountPicker from '@/components/Accounts/AccountPicker';
import { countOf } from '@/components/Accounts/format';
import { useOpenAccounts } from '@/components/Accounts/useOpenAccounts';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';

interface ChangeAccountProps {
    open: boolean;
    transactions: { id: number }[];
    onMoved: (moved: any[]) => void;
    onClose: () => void;
}

// "Move 3 transactions"
export const moveLabel = (count: number) => `Move ${countOf(count, 'transaction', 'transactions')}`;

// Puts the selected transactions on one account (or on none); nothing changes until the button says how many
export default function ChangeAccount({ open, transactions, onMoved, onClose }: ChangeAccountProps) {
    const { accounts } = useOpenAccounts();
    // undefined until something is picked: "No account" (null) is a choice too
    const [accountId, setAccountId] = useState<number | null | undefined>(undefined);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');

    useEffect(() => {
        if (!open) return;

        setAccountId(undefined);
        setError('');
    }, [open]);

    const count = transactions.length;

    const move = () => {
        if (accountId === undefined || saving) return;

        setSaving(true);
        setError('');
        changeTransactionsAccount(
            transactions.map((transaction) => transaction.id),
            accountId,
        )
            .then((moved: any[]) => onMoved(moved))
            .catch((failure: Error) => setError(failure.message || 'Couldn’t move them. Try again.'))
            .finally(() => setSaving(false));
    };

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent>
                <DialogTitle>Move to account</DialogTitle>
                <DialogDescription>Their brands and categories stay as they are.</DialogDescription>
                <div className="space-y-4">
                    <div>
                        <Label htmlFor="move-account">Account</Label>
                        <AccountPicker id="move-account" accounts={accounts} value={accountId} onChange={setAccountId} className="mt-1" />
                    </div>

                    {error && <p className="text-[12.5px] text-destructive">{error}</p>}

                    <div className="flex items-center justify-end pt-2">
                        <Button onClick={move} disabled={accountId === undefined || saving}>
                            {saving ? 'Moving…' : moveLabel(count)}
                        </Button>
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}
