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
import { createTransfer, transferError } from '@/Api/transfers';
import type { AddOptions } from '@/hooks/useDataChanged';
import { mainCurrency } from '@/components/Wallet/format';
import {
    addTypeOptions,
    brandsFirst,
    canTransfer,
    defaultAccountId,
    naturalDirection,
    startingAccounts,
    toChoices,
    transferPayload,
    transferReady,
    type AddType,
    type PickerBrand,
} from './addByHand';
import Segmented from './Segmented';
import { useReceived } from './useReceived';

interface CreateProps {
    brands: PickerBrand[];
    showCreate: boolean;
    // What the add request asked for: a transfer, and the page's own account
    start?: AddOptions;
    onClose: () => void;
    onCreate: (transaction: unknown) => void;
}

// Most transactions added by hand happened today
const today = () => format(new Date(), 'yyyy-MM-dd');
// The owner's own clock, which the server's may not agree with
const now = () => format(new Date(), 'HH:mm:ss');

export const brandLabel = (item: PickerBrand | null) => (item ? `${item.name} (${item.category?.name ?? 'N/A'})` : '');

// Add by hand: Expense or Income (the amount, day, brand and the account it's on), or a Transfer between two accounts
export default function Create({ brands, showCreate, start, onClose, onCreate }: CreateProps) {
    const { accounts, lastAccountId } = useOpenAccounts();
    const [wasOpen, setWasOpen] = useState(false);
    const [type, setType] = useState<AddType>('out');
    // Picked by hand: a brand chosen afterwards no longer changes it
    const [directionChosen, setDirectionChosen] = useState(false);
    const [amount, setAmount] = useState('');
    const [brand, setBrand] = useState<PickerBrand | null>(null);
    const [createdAt, setCreatedAt] = useState(today);
    const [note, setNote] = useState('');
    const [accountId, setAccountId] = useState<number | null>(() => defaultAccountId(accounts, lastAccountId));
    // A transfer's sides; undefined until picked
    const [fromId, setFromId] = useState<number | undefined>(undefined);
    const [toId, setToId] = useState<number | undefined>(undefined);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const hasAccounts = accounts.length > 0;
    const options = addTypeOptions(accounts);
    // Transfer goes away with the second open account
    const shownType: AddType = type === 'transfer' && !canTransfer(accounts) ? 'out' : type;
    const isTransfer = shownType === 'transfer';
    const direction: Direction = shownType === 'transfer' ? 'out' : shownType;
    // Between two currencies, what arrived: today's rate until typed
    const received = useReceived(accounts, fromId, toId, amount);

    // Opening a fresh form starts on Expense (or Transfer, when asked) and the page's account, else the one last used;
    // a draft closed by accident keeps what it had, turning to a transfer when that's what was asked
    if (showCreate !== wasOpen) {
        setWasOpen(showCreate);
        if (showCreate && !brand && amount === '') {
            const starting = startingAccounts(accounts, lastAccountId, start?.accountId);
            setType(start?.mode ?? 'out');
            setDirectionChosen(false);
            setAccountId(starting.accountId);
            setFromId(starting.fromId);
            setToId(starting.toId);
            received.reset();
            setError(null);
        } else if (showCreate && start?.mode) {
            setType(start.mode);
        }
    }

    const sortedBrands = useMemo(() => brandsFirst(brands, direction), [brands, direction]);
    const askReceived = isTransfer && received.ask;
    const draft = { fromId, toId, amount, received: received.value, createdAt, note };
    const isReady = isTransfer ? transferReady(draft, askReceived) : Number(amount) > 0 && brand !== null && createdAt !== '';
    // Amounts are in their account's currency
    const currencyOf = (id: number | null | undefined) => accounts.find((account) => account.id === id)?.currency ?? mainCurrency();

    const chooseType = (next: AddType) => {
        setType(next);
        if (next !== 'transfer') setDirectionChosen(true);
        setError(null);
    };

    // Until Expense or Income is picked by hand, the brand's own side decides: Salary is money in
    const chooseBrand = (item: PickerBrand | null) => {
        setBrand(item);
        if (item && !directionChosen && type !== 'transfer') setType(naturalDirection(item.category?.type));
    };

    // From and To are never the same account: picking To's as From clears To
    const chooseFrom = (value: number | null | undefined) => {
        setFromId(value ?? undefined);
        if (value != null && value === toId) setToId(undefined);
    };

    const reset = () => {
        setBrand(null);
        setAmount('');
        setCreatedAt(today());
        setNote('');
        setType('out');
        setDirectionChosen(false);
        setToId(undefined);
        received.reset();
    };

    const finish = (transaction: unknown) => {
        onCreate(transaction);
        reset();
        onClose();
    };

    const handleCreate = () => {
        if (loading || !isReady) return;

        setLoading(true);
        setError(null);

        if (isTransfer) {
            createTransfer(transferPayload(draft, today(), now(), askReceived))
                .then(({ transactions }: { transactions: unknown[] }) => finish(transactions?.[0]))
                .catch((reason: unknown) => setError(transferError(reason, 'Couldn’t add the transfer. Try again.')))
                .finally(() => setLoading(false));

            return;
        }

        if (!brand) return;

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
            .then(({ data }: { data: { transaction: unknown } }) => finish(data.transaction))
            .catch(() => setError('Couldn’t add it. Try again.'))
            .finally(() => setLoading(false));
    };

    return (
        <Dialog open={showCreate} onOpenChange={(open) => !open && onClose()}>
            <DialogContent aria-describedby={undefined}>
                <DialogTitle>Add a transaction</DialogTitle>
                <div className="space-y-4">
                    <Segmented label="Type" options={options} value={shownType} onChange={chooseType} />

                    <div>
                        <Label htmlFor="add-amount">{`Amount (${currencyOf(isTransfer ? fromId : hasAccounts ? accountId : null)})`}</Label>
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

                    {isTransfer ? (
                        <>
                            <div>
                                <Label htmlFor="add-from">From</Label>
                                <AccountPicker
                                    id="add-from"
                                    accounts={accounts}
                                    value={fromId}
                                    onChange={chooseFrom}
                                    allowNone={false}
                                    className="mt-1"
                                />
                            </div>

                            <div>
                                <Label htmlFor="add-to">To</Label>
                                <AccountPicker
                                    id="add-to"
                                    accounts={toChoices(accounts, fromId)}
                                    value={toId}
                                    onChange={(value) => setToId(value ?? undefined)}
                                    allowNone={false}
                                    className="mt-1"
                                />
                            </div>

                            {askReceived && (
                                <div>
                                    <Label htmlFor="add-received">{`Received (${currencyOf(toId)})`}</Label>
                                    <Input
                                        id="add-received"
                                        type="number"
                                        name="received"
                                        inputMode="decimal"
                                        min={0}
                                        step="any"
                                        placeholder="0.00"
                                        value={received.value}
                                        className="mt-1 font-rounded tabular"
                                        onChange={(event) => received.set(event.target.value)}
                                    />
                                    {received.atRate && (
                                        <p className="mt-1 text-[12.5px] text-muted-foreground">At today’s rate. Change it to what arrived.</p>
                                    )}
                                </div>
                            )}
                        </>
                    ) : (
                        <>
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
                        </>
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
