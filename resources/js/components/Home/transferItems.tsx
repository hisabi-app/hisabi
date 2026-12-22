import { isLeg, pairDetail, suggestionTitle, transferAmount, waitingDetail, waitingTitle } from '@/components/Transfers/format';
import TransferTile from '@/components/Transfers/TransferTile';
import type { TransferLeg, TransferPair } from '@/components/Transfers/types';
import { amount } from '@/components/Wallet/format';
import type { NeedsYouItem } from './NeedsYou';
import type { Transaction } from './types';

// More waiting legs than this fold into one item, as new card numbers do
const SHOWN_LEGS = 3;

function Arrows() {
    return (
        <span aria-hidden="true" className="contents">
            <TransferTile />
        </span>
    );
}

// "Looks like 2 transfers": one item for every suggested pair, starting with the first
export function transferSuggestionItems(
    transfers: { count: number; items: TransferPair[] } | undefined,
    onCheck: (pairs: TransferPair[]) => void,
    today = new Date(),
): NeedsYouItem[] {
    if (!transfers || transfers.count === 0 || transfers.items.length === 0) return [];

    return [
        {
            key: 'transfers',
            tile: <Arrows />,
            title: suggestionTitle(transfers.count),
            detail: pairDetail(transfers.items[0], today),
            action: 'Check',
            onAction: () => onCheck(transfers.items),
        },
    ];
}

// "Where did 2,000.00 go?": a leg waiting for its other side, one item each, newest first; past three they fold into one
export function waitingLegItems(
    waiting: { count: number; items: Transaction[] } | undefined,
    onChoose: (leg: TransferLeg) => void,
    today = new Date(),
): NeedsYouItem[] {
    const legs = (waiting?.items ?? []).filter(isLeg);
    if (!waiting || waiting.count === 0 || legs.length === 0) return [];

    if (waiting.count > SHOWN_LEGS) {
        return [
            {
                key: 'waiting-legs',
                tile: <Arrows />,
                title: `${amount(waiting.count)} transfers need their other account`,
                detail: legs
                    .slice(0, SHOWN_LEGS)
                    .map((leg) => transferAmount(leg))
                    .join(', '),
                action: 'Choose',
                onAction: () => onChoose(legs[0]),
            },
        ];
    }

    return legs.map((leg) => ({
        key: `waiting-${leg.id}`,
        tile: <Arrows />,
        title: waitingTitle(leg),
        detail: waitingDetail(leg, today),
        action: 'Choose',
        onAction: () => onChoose(leg),
    }));
}
