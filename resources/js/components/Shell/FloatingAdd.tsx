import { PlusIcon } from '@phosphor-icons/react';

import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import type { AddRequest } from '@/hooks/useDataChanged';
import { addEntries } from './addEntries';
import type { NavAccount } from './navigation';

interface FloatingAddProps {
    accounts: NavAccount[];
    // The page's own account: Add by hand and Transfer start on it
    accountId?: number | null;
    onAdd: (request: AddRequest) => void;
}

// Add on laptops: a round + floating at the bottom right of every page; phones use the + in the dock instead
export default function FloatingAdd({ accounts, accountId, onAdd }: FloatingAddProps) {
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button
                    type="button"
                    aria-label="Add"
                    className="group fixed right-3 bottom-3 z-30 hidden size-13 place-items-center rounded-full bg-primary text-primary-foreground shadow-float outline-none transition-[background-color,transform,box-shadow] duration-150 ease-out-quint hover:bg-primary/85 focus-visible:ring-[3px] focus-visible:ring-ring/50 active:scale-95 motion-reduce:active:scale-100 md:grid"
                >
                    {/* Turns into a × while the menu is open */}
                    <PlusIcon
                        size={22}
                        weight="bold"
                        className="transition-transform duration-300 ease-out-quint group-data-[state=open]:rotate-45 motion-reduce:transition-none"
                        aria-hidden="true"
                    />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent side="top" align="end" sideOffset={8} className="w-[200px]">
                {addEntries(accounts, accountId).map(({ key, label, icon: Icon, request }) => (
                    <DropdownMenuItem key={key} onSelect={() => onAdd(request)}>
                        <Icon aria-hidden="true" />
                        {label}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
