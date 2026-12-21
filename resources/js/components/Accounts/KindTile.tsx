import { TILE_SIZES } from '@/components/Wallet/Tile';
import { cn } from '@/lib/utils';
import { kindLook } from './kinds';
import type { AccountKind } from './types';

interface KindTileProps {
    kind: AccountKind;
    size?: keyof typeof TILE_SIZES;
    className?: string;
}

// An account's kind: its white icon on ink, never a category color (color stays with categories)
export default function KindTile({ kind, size = 'md', className }: KindTileProps) {
    const { box, icon: iconSize } = TILE_SIZES[size];
    const { icon: Icon, label } = kindLook(kind);

    return (
        <span role="img" aria-label={label} className={cn('grid shrink-0 place-items-center bg-primary text-primary-foreground', box, className)}>
            <Icon size={iconSize} weight="bold" aria-hidden="true" />
        </span>
    );
}
