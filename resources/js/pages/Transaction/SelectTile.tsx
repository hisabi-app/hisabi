import { CheckIcon } from '@phosphor-icons/react';

import Tile from '@/components/Wallet/Tile';
import { cn } from '@/lib/utils';

interface SelectTileProps {
    category?: { name?: string; color?: string | null; icon?: string | null } | null;
    selected: boolean;
    label: string;
    onToggle: () => void;
    className?: string;
}

// A row's category tile that also selects the row: under the pointer (or keyboard focus) it shows
// a check to click, and a selected row keeps the check, in ink. Phones have no hover: a tap selects.
export default function SelectTile({ category, selected, label, onToggle, className }: SelectTileProps) {
    return (
        <button
            type="button"
            role="checkbox"
            aria-checked={selected}
            aria-label={label}
            onClick={(event) => {
                // The row toggles too once something is selected; this click is the tile's alone
                event.stopPropagation();
                onToggle();
            }}
            className={cn('group/tile relative size-9 shrink-0 rounded-[10px] outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50', className)}
        >
            <Tile color={category?.color} icon={category?.icon} />
            <span
                aria-hidden="true"
                className={cn(
                    'absolute inset-0 grid place-items-center rounded-[10px] transition-[opacity,background-color,color] duration-150 ease-out-quint',
                    selected
                        ? 'bg-primary text-primary-foreground'
                        : 'bg-card text-muted-foreground opacity-0 ring-[1.5px] ring-muted-foreground/35 ring-inset group-hover/tile:opacity-100 group-focus-visible/tile:opacity-100',
                )}
            >
                <CheckIcon size={18} weight="bold" className={cn(selected && 'pop')} />
            </span>
        </button>
    );
}
