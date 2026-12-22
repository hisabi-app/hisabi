import { useEffect, useMemo, useState } from 'react';
import { format } from 'date-fns';

import { updateTransaction, deleteTransaction } from '@/Api';
import AccountPicker from '@/components/Accounts/AccountPicker';
import type { AccountSummary } from '@/components/Accounts/types';
import { useOpenAccounts } from '@/components/Accounts/useOpenAccounts';
import { accountChoices, directionOf, DIRECTION_OPTIONS, type PickerBrand } from '@/components/Domain/addByHand';
import Segmented from '@/components/Domain/Segmented';
import Combobox from '@/components/Global/Combobox';
import type { Direction } from '@/components/Home/types';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { LongPressButton } from '@/components/ui/long-press-button';
import { mainCurrency } from '@/components/Wallet/format';

export interface EditableTransaction {
    id: number;
    amount: number | string;
    created_at: string;
    note: string | null;
    brand: { id: number | null; name: string; category?: { id?: number; name: string; type?: string } | null } | null;
    direction?: Direction;
    // Missing when the screen that opened it doesn't know (then it's left as it is unless changed)
    account?: AccountSummary | null;
}

interface EditProps {
    transaction: EditableTransaction | null;
    brands: PickerBrand[];
    onUpdate: (transaction: any) => void;
    onDelete: (transaction: EditableTransaction) => void;
    onClose: () => void;
}

const brandLabel = (item: PickerBrand | null) => (item ? `${item.name} (${item.category?.name ?? 'N/A'})` : '');

// The owner's own clock, which the server's may not agree with
const today = () => format(new Date(), 'yyyy-MM-dd');
const now = () => format(new Date(), 'HH:mm:ss');

export default function Edit({ transaction, brands, onUpdate, onDelete, onClose }: EditProps) {
    const { accounts } = useOpenAccounts();
    const [amount, setAmount] = useState<string>('');
    const [createdAt, setCreatedAt] = useState('');
    const [brand, setBrand] = useState<PickerBrand | null>(null);
    const [note, setNote] = useState('');
    const [direction, setDirection] = useState<Direction>('out');
    const [accountId, setAccountId] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);

    const startDirection = transaction ? directionOf(transaction) : 'out';
    const startAccountId = transaction?.account?.id ?? null;
    // Its own account stays pickable after it's closed
    const choices = useMemo(() => accountChoices(accounts, transaction?.account), [accounts, transaction?.account]);

    useEffect(() => {
        if (!transaction) return;

        // Always shown positive (B5): a refund is stored negative, and Expense/Income (direction) says which way
        setAmount(String(Math.abs(Number(transaction.amount))));
        // A transaction whose brand was deleted has none until one is picked
        setBrand(transaction.brand?.id ? (transaction.brand as PickerBrand) : null);
        setCreatedAt(transaction.created_at);
        setNote(transaction.note ?? '');
        setDirection(directionOf(transaction));
        setAccountId(transaction.account?.id ?? null);
        setError(null);
    }, [transaction]);

    const handleUpdate = () => {
        if (!transaction || !brand) return;

        setError(null);
        // A date left as it is stays date-only, keeping its own time (an SMS's); changed to today it sends a
        // time too, so a balance checked earlier today still counts it (B6) — a changed past day stays date-only
        const dateChangedToToday = createdAt !== transaction.created_at && createdAt === today();
        updateTransaction({
            id: transaction.id,
            amount,
            brandId: brand.id,
            createdAt: dateChangedToToday ? `${createdAt} ${now()}` : createdAt,
            note,
            // Only what changed, so a screen that doesn't know the account never takes it off
            direction: direction !== startDirection ? direction : undefined,
            accountId: accountId !== startAccountId ? accountId : undefined,
        })
            .then(({ data }: { data: { transaction: any } }) => {
                onUpdate(data.transaction);
                onClose();
            })
            .catch(() => setError('Couldn’t save it. Try again.'));
    };

    const handleDelete = () => {
        if (!transaction) return;

        const transactionToDelete = transaction;
        deleteTransaction(transactionToDelete.id)
            .then(() => {
                onDelete(transactionToDelete);
                onClose();
            })
            .catch(() => setError('Couldn’t delete it. Try again.'));
    };

    return (
        <Dialog open={!!transaction} onOpenChange={(open) => !open && onClose()}>
            <DialogContent aria-describedby={undefined}>
                <DialogTitle>Edit transaction</DialogTitle>
                {transaction && (
                    <div className="space-y-4">
                        <Segmented label="Type" options={DIRECTION_OPTIONS} value={direction} onChange={setDirection} />

                        <div>
                            <Label htmlFor="edit-amount">{`Amount (${choices.find((account) => account.id === accountId)?.currency ?? mainCurrency()})`}</Label>
                            <Input
                                id="edit-amount"
                                type="number"
                                name="amount"
                                inputMode="decimal"
                                step="any"
                                value={amount}
                                className="mt-1 font-rounded tabular"
                                onChange={(event) => setAmount(event.target.value)}
                            />
                        </div>

                        <div>
                            <Label htmlFor="edit-date">Date</Label>
                            <Input
                                id="edit-date"
                                type="date"
                                name="date"
                                value={createdAt}
                                className="mt-1"
                                onChange={(event) => setCreatedAt(event.target.value)}
                            />
                        </div>

                        <div>
                            <Combobox
                                label="Brand"
                                items={brands}
                                initialSelectedItem={brand}
                                onChange={(item) => setBrand(item)}
                                displayInputValue={brandLabel}
                                displayOptionValue={brandLabel}
                            />
                            {!brand && <p className="mt-1.5 text-[12.5px] text-muted-foreground">Its brand was deleted. Pick one to save.</p>}
                        </div>

                        {choices.length > 0 && (
                            <div>
                                <Label htmlFor="edit-account">Account</Label>
                                <AccountPicker
                                    id="edit-account"
                                    accounts={choices}
                                    value={accountId}
                                    onChange={(value) => setAccountId(value ?? null)}
                                    className="mt-1"
                                />
                            </div>
                        )}

                        <div>
                            <Label htmlFor="edit-note">Note (optional)</Label>
                            <Input
                                id="edit-note"
                                type="text"
                                name="note"
                                value={note}
                                className="mt-1"
                                onChange={(event) => setNote(event.target.value)}
                            />
                        </div>

                        {error && <p className="text-[12.5px] text-destructive">{error}</p>}

                        <div className="flex items-center justify-end gap-2 pt-2">
                            <LongPressButton onLongPress={handleDelete}>Hold to Delete</LongPressButton>
                            <Button onClick={handleUpdate} disabled={!brand}>
                                Save
                            </Button>
                        </div>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
