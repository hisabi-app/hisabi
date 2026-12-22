import { useEffect, useState } from 'react';
import { CaretLeftIcon, EyeSlashIcon, StorefrontIcon, type Icon } from '@phosphor-icons/react';

import KindTile from '@/components/Accounts/KindTile';
import { useOpenAccounts } from '@/components/Accounts/useOpenAccounts';
import { brandsFirst, type PickerBrand } from '@/components/Domain/addByHand';
import Combobox from '@/components/Global/Combobox';
import { Button } from '@/components/ui/button';
import { SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { getAllBrands } from '@/Api';
import { settleLeg, transferError } from '@/Api/transfers';
import { cn } from '@/lib/utils';
import { legDirection, waitingDetail, waitingTitle } from './format';
import type { SettleChoice, TransferLeg } from './types';

const row =
    '-mx-2 grid w-[calc(100%+1rem)] grid-cols-[36px_minmax(0,1fr)_auto] items-center gap-x-3 rounded-xl px-2 py-2.5 text-left transition-colors duration-150 hover:bg-secondary/60 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none disabled:pointer-events-none';

const brandLabel = (item: PickerBrand | null) => (item ? `${item.name} (${item.category?.name ?? 'N/A'})` : '');

// The choices that aren't one of your accounts sit on a quiet tile
function QuietTile({ icon: TileIcon }: { icon: Icon }) {
    return (
        <span className="grid size-9 place-items-center rounded-[10px] bg-secondary text-foreground ring-1 ring-border ring-inset" aria-hidden="true">
            <TileIcon size={18} weight="bold" />
        </span>
    );
}

// A leg still waiting for its other side: which account did it go to (or come from)? Picking one links the matching leg
// there or makes it; "An account I don't track" closes it one-sided; "Not a transfer" makes it a brand's transaction.
export default function SettleLeg({ leg, onDone }: { leg: TransferLeg; onDone: () => void }) {
    const { accounts } = useOpenAccounts();
    const direction = legDirection(leg);
    const incoming = direction === 'in';
    const choices = accounts.filter((account) => account.id !== leg.account?.id);
    // The choice being saved; kept after it's done, so nothing else can be picked while the sheet closes
    const [saving, setSaving] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [pickingBrand, setPickingBrand] = useState(false);
    const [brands, setBrands] = useState<PickerBrand[] | null>(null);
    const [brand, setBrand] = useState<PickerBrand | null>(null);

    useEffect(() => {
        if (!pickingBrand || brands !== null) return;

        getAllBrands()
            .then(({ data }: { data: { allBrands: PickerBrand[] } }) => setBrands(brandsFirst(data.allBrands, direction)))
            .catch(() => {
                setBrands([]);
                setError('Couldn’t load the brands. Try again.');
            });
    }, [pickingBrand, brands, direction]);

    const settle = (key: string, choice: SettleChoice) => {
        if (saving !== null) return;

        setSaving(key);
        setError(null);
        settleLeg(leg.id, choice)
            .then(onDone)
            .catch((reason: unknown) => {
                setError(transferError(reason, 'Couldn’t save it. Try again.'));
                setSaving(null);
            });
    };

    if (pickingBrand) {
        return (
            <form
                className="grid gap-4 p-5 pt-[18px]"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (brand) settle('brand', { brand_id: brand.id });
                }}
            >
                <button
                    type="button"
                    onClick={() => {
                        setPickingBrand(false);
                        setError(null);
                    }}
                    className="-mb-2 inline-flex w-fit items-center gap-0.5 rounded text-[13px] font-medium text-muted-foreground hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                >
                    <CaretLeftIcon size={13} weight="bold" aria-hidden="true" />
                    {incoming ? 'Where it came from' : 'Where it went'}
                </button>
                <div className="grid gap-1 pr-10">
                    <SheetTitle className="text-xl font-bold tracking-[-0.02em]">Which brand was it?</SheetTitle>
                    <SheetDescription>
                        {leg.account ? `It becomes an ordinary transaction on ${leg.account.name}.` : 'It becomes an ordinary transaction.'}
                    </SheetDescription>
                </div>

                {brands === null ? (
                    <Skeleton className="h-10 w-full" />
                ) : (
                    <Combobox
                        label="Brand"
                        items={brands}
                        initialSelectedItem={brand}
                        onChange={setBrand}
                        displayInputValue={brandLabel}
                        displayOptionValue={brandLabel}
                    />
                )}

                {error && <p className="text-[12.5px] text-destructive">{error}</p>}

                <div className="flex justify-end">
                    <Button type="submit" disabled={!brand || saving !== null}>
                        {saving === 'brand' ? 'Saving…' : 'Save'}
                    </Button>
                </div>
            </form>
        );
    }

    const others = [
        { key: 'untracked', icon: EyeSlashIcon, label: 'An account I don’t track', onClick: () => settle('untracked', { untracked: true }) },
        {
            key: 'not',
            icon: StorefrontIcon,
            label: 'Not a transfer',
            onClick: () => {
                setError(null);
                setPickingBrand(true);
            },
        },
    ];

    return (
        <div className="grid gap-4 p-5 pt-[18px]">
            <div className="grid gap-1 pr-10">
                <SheetTitle className="text-xl font-bold tracking-[-0.02em]">{waitingTitle(leg)}</SheetTitle>
                <SheetDescription>
                    {waitingDetail(leg)}. {incoming ? 'Which account did it come from?' : 'Which account did it go to?'}
                </SheetDescription>
            </div>

            <div className="divide-y" aria-busy={saving !== null}>
                {choices.map((account, index) => (
                    <div key={account.id}>
                        <button
                            type="button"
                            onClick={() => settle(`account-${account.id}`, { account_id: account.id })}
                            disabled={saving !== null}
                            className={cn(row, 'rise', saving !== null && saving !== `account-${account.id}` && 'opacity-50')}
                            style={{ '--i': index } as React.CSSProperties}
                        >
                            {/* The name says it; the kind's label would only be read before it */}
                            <span aria-hidden="true" className="contents">
                                <KindTile kind={account.kind} />
                            </span>
                            <span className="truncate font-semibold">{account.name}</span>
                            {saving === `account-${account.id}` && <span className="text-sm text-muted-foreground">Saving…</span>}
                        </button>
                    </div>
                ))}
                {others.map((other, index) => (
                    <div key={other.key}>
                        <button
                            type="button"
                            onClick={other.onClick}
                            disabled={saving !== null}
                            className={cn(row, 'rise', saving !== null && saving !== other.key && 'opacity-50')}
                            style={{ '--i': choices.length + index } as React.CSSProperties}
                        >
                            <QuietTile icon={other.icon} />
                            <span className="truncate font-semibold">{other.label}</span>
                            {saving === other.key && <span className="text-sm text-muted-foreground">Saving…</span>}
                        </button>
                    </div>
                ))}
            </div>

            {error ? (
                <p className="text-sm text-destructive">{error}</p>
            ) : (
                choices.length > 0 && (
                    <p className="text-[12.5px] text-muted-foreground">
                        {incoming
                            ? 'If the account you pick has the money going out, the two are linked; if not, it’s added there.'
                            : 'If the account you pick has the money coming in, the two are linked; if not, it’s added there.'}
                    </p>
                )
            )}
        </div>
    );
}
