import { useMemo, useState } from 'react';
import { format } from 'date-fns';

import AccountPicker from '@/components/Accounts/AccountPicker';
import { useOpenAccounts } from '@/components/Accounts/useOpenAccounts';
import Combobox from '@/components/Global/Combobox';
import type { Direction } from '@/components/Home/types';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { createTransaction } from '@/Api';
import { getAppCurrency } from '@/Utils';
import { brandsFirst, defaultAccountId, DIRECTION_OPTIONS, naturalDirection, type PickerBrand } from './addByHand';
import Segmented from './Segmented';

interface CreateProps {
    brands: PickerBrand[];
    showCreate: boolean;
    onClose: () => void;
    onCreate: (transaction: unknown) => void;
}

// Most transactions added by hand happened today
const today = () => format(new Date(), 'yyyy-MM-dd');
// The owner's own clock, which the server's may not agree with
const now = () => format(new Date(), 'HH:mm:ss');

export const brandLabel = (item: PickerBrand | null) => (item ? `${item.name} (${item.category?.name ?? 'N/A'})` : '');

// Add by hand: Expense or Income, then the amount, day, brand and the account it's on
export default function Create({ brands, showCreate, onClose, onCreate }: CreateProps) {
    const { accounts, lastAccountId } = useOpenAccounts();
    const [wasOpen, setWasOpen] = useState(false);
    const [direction, setDirection] = useState<Direction>('out');
    // Picked by hand: a brand chosen afterwards no longer changes it
    const [directionChosen, setDirectionChosen] = useState(false);
    const [amount, setAmount] = useState('');
    const [brand, setBrand] = useState<PickerBrand | null>(null);
    const [createdAt, setCreatedAt] = useState(today);
    const [note, setNote] = useState('');
    const [accountId, setAccountId] = useState<number | null>(() => defaultAccountId(accounts, lastAccountId));
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const hasAccounts = accounts.length > 0;

    // Opening a fresh form starts on Expense and the account last used; a draft closed by accident keeps what it had
    if (showCreate !== wasOpen) {
        setWasOpen(showCreate);
        if (showCreate && !brand && amount === '') {
            setDirection('out');
            setDirectionChosen(false);
            setAccountId(defaultAccountId(accounts, lastAccountId));
            setError(null);
        }
    }

    const sortedBrands = useMemo(() => brandsFirst(brands, direction), [brands, direction]);
    const isReady = Number(amount) > 0 && brand !== null && createdAt !== '';

    const chooseDirection = (next: Direction) => {
        setDirection(next);
        setDirectionChosen(true);
    };

    // Until Expense or Income is picked by hand, the brand's own side decides: Salary is money in
    const chooseBrand = (item: PickerBrand | null) => {
        setBrand(item);
        if (item && !directionChosen) setDirection(naturalDirection(item.category?.type));
    };

    const reset = () => {
        setBrand(null);
        setAmount('');
        setCreatedAt(today());
        setNote('');
        setDirection('out');
        setDirectionChosen(false);
    };

    const handleCreate = () => {
        if (loading || !isReady || !brand) return;

        setLoading(true);
        setError(null);
        createTransaction({
            amount: Number(amount),
            brandId: brand.id,
            // Today sits at this moment, not midnight, so a balance checked earlier today still counts it (B6)
            createdAt: createdAt === today() ? `${createdAt} ${now()}` : createdAt,
            note,
            direction,
            // Without accounts there's nothing to pick, and nothing is sent
            accountId: hasAccounts ? accountId : undefined,
        })
            .then(({ data }: { data: { transaction: unknown } }) => {
                onCreate(data.transaction);
                reset();
                onClose();
            })
            .catch(() => setError('Couldn’t add it. Try again.'))
            .finally(() => setLoading(false));
    };

    return (
        <Dialog open={showCreate} onOpenChange={(open) => !open && onClose()}>
            <DialogContent aria-describedby={undefined}>
                <DialogTitle>Add a transaction</DialogTitle>
                <div className="space-y-4">
                    <Segmented label="Type" options={DIRECTION_OPTIONS} value={direction} onChange={chooseDirection} />

                    <div>
                        <Label htmlFor="add-amount">{`Amount (${getAppCurrency()})`}</Label>
                        <Input
                            id="add-amount"
                            type="number"
                            name="amount"
                            inputMode="decimal"
                            min={0}
                            step="any"
                            placeholder="0.00"
                            value={amount}
                            className="mt-1 font-rounded tabular"
                            onChange={(event) => setAmount(event.target.value)}
                        />
                    </div>

                    <div>
                        <Label htmlFor="add-date">Date</Label>
                        <Input
                            id="add-date"
                            type="date"
                            name="date"
                            value={createdAt}
                            className="mt-1"
                            onChange={(event) => setCreatedAt(event.target.value)}
                        />
                    </div>

                    <Combobox
                        label="Brand"
                        items={sortedBrands}
                        initialSelectedItem={brand}
                        onChange={chooseBrand}
                        displayInputValue={brandLabel}
                        displayOptionValue={brandLabel}
                    />

                    {hasAccounts && (
                        <div>
                            <Label htmlFor="add-account">Account</Label>
                            <AccountPicker
                                id="add-account"
                                accounts={accounts}
                                value={accountId}
                                onChange={(value) => setAccountId(value ?? null)}
                                className="mt-1"
                            />
                        </div>
                    )}

                    <div>
                        <Label htmlFor="add-note">Note (optional)</Label>
                        <Input
                            id="add-note"
                            type="text"
                            name="note"
                            value={note}
                            className="mt-1"
                            onChange={(event) => setNote(event.target.value)}
                        />
                    </div>

                    {error && <p className="text-[12.5px] text-destructive">{error}</p>}

                    <div className="flex items-center justify-end pt-2">
                        <Button disabled={!isReady || loading} onClick={handleCreate}>
                            {loading ? 'Adding…' : 'Add'}
                        </Button>
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}
