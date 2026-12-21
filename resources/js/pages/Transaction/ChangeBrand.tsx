import { useEffect, useState } from 'react';

import { changeTransactionsBrand } from '@/Api';
import Combobox from '@/components/Global/Combobox';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';

interface ChangeBrandProps {
    open: boolean;
    transactions: { id: number }[];
    brands: any[];
    onMoved: (moved: any[]) => void;
    onClose: () => void;
}

const brandLabel = (item: any) => (item ? `${item.name} (${item.category?.name ?? 'N/A'})` : '');

// Moves the selected transactions to one brand; nothing changes until the button says how many
export default function ChangeBrand({ open, transactions, brands, onMoved, onClose }: ChangeBrandProps) {
    const [brand, setBrand] = useState<any>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');

    useEffect(() => {
        if (!open) return;

        setBrand(null);
        setError('');
    }, [open]);

    const count = transactions.length;

    const move = () => {
        if (!brand || saving) return;

        setSaving(true);
        setError('');
        changeTransactionsBrand({ ids: transactions.map((transaction) => transaction.id), brandId: brand.id })
            .then(({ data }) => onMoved(data.transactions))
            .catch((failure: Error) => setError(failure.message))
            .finally(() => setSaving(false));
    };

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent>
                <DialogTitle>Change brand</DialogTitle>
                <div className="space-y-4">
                    <Combobox label="Brand" items={brands} initialSelectedItem={null} onChange={setBrand} displayInputValue={brandLabel} displayOptionValue={brandLabel} />

                    {error && <p className="text-[12.5px] text-destructive">{error}</p>}

                    <div className="flex items-center justify-end pt-2">
                        <Button onClick={move} disabled={!brand || saving}>
                            {saving ? 'Moving…' : `Move ${count} ${count === 1 ? 'transaction' : 'transactions'}`}
                        </Button>
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}
