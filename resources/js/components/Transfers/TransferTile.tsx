import { ArrowsLeftRightIcon } from '@phosphor-icons/react';

import { TILE_SIZES } from '@/components/Wallet/Tile';
import { cn } from '@/lib/utils';

interface TransferTileProps {
    size?: keyof typeof TILE_SIZES;
    className?: string;
    // Read out for the tile; a row's title usually says it already
    label?: string;
}

// Money moved between accounts: grey, with ink arrows. Never a category's color, since a transfer has none.
export default function TransferTile({ size = 'md', className, label = 'Transfer' }: TransferTileProps) {
    const { box, icon } = TILE_SIZES[size];

    return (
        <span role="img" aria-label={label} className={cn('grid shrink-0 place-items-center bg-secondary text-foreground', box, className)}>
            <ArrowsLeftRightIcon size={icon} weight="bold" aria-hidden="true" />
        </span>
    );
}
