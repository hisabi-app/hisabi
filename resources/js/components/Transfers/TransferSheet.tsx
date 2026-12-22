import { useEffect, useState } from 'react';

import { accountsChanged } from '@/components/Accounts/refresh';
import { Sheet, SheetContent } from '@/components/ui/sheet';
import EditTransfer from './EditTransfer';
import SettleLeg from './SettleLeg';
import type { TransferLeg } from './types';

interface TransferSheetProps {
    // The leg whose row was tapped; the sheet is open while there is one
    leg: TransferLeg | null;
    onClose: () => void;
    // After a save, unlink, delete or settle. By default open pages reload, and the sidebar's balances with them.
    onChanged?: () => void;
}

// A transfer, from any of its rows (Transactions, Home's Recent, an account's activity): edit, unlink or delete it.
// A leg still waiting for its other side asks where it went instead.
export default function TransferSheet({ leg, onClose, onChanged = accountsChanged }: TransferSheetProps) {
    // Kept while the sheet slides out
    const [last, setLast] = useState<TransferLeg | null>(leg);
    const shown = leg ?? last;

    useEffect(() => {
        if (leg) setLast(leg);
    }, [leg]);

    const done = () => {
        onChanged();
        onClose();
    };

    const settling = shown !== null && (shown.transfer.waiting || shown.transfer.id === null);

    return (
        <Sheet open={leg !== null} onOpenChange={(open) => !open && onClose()}>
            <SheetContent side="right" className="gap-0 overflow-y-auto p-0 sm:max-w-[400px]">
                {shown &&
                    (settling ? (
                        <SettleLeg key={`settle-${shown.id}`} leg={shown} onDone={done} />
                    ) : (
                        <EditTransfer key={`edit-${shown.id}`} leg={shown} onDone={done} />
                    ))}
            </SheetContent>
        </Sheet>
    );
}
