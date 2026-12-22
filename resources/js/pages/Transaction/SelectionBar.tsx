import { CaretUpIcon, XIcon } from '@phosphor-icons/react';

import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';

interface SelectionBarProps {
    count: number;
    allSelected: boolean;
    onToggleAll: () => void;
    onChangeBrand: () => void;
    // Only once there are accounts to move them to
    onMoveToAccount?: () => void;
    onClear: () => void;
}

const action = 'bg-card px-3 text-[13px] text-foreground hover:bg-card/90 sm:px-4 sm:text-sm';

// What to do with the selected transactions, floating at the bottom of the screen: above the dock
// on phones, centred on the content beside the sidebar on laptops. A little tighter on phones, so
// "100 selected" and "Deselect all" still fit a 360px screen; there, with accounts, both moves share
// one Move button.
export default function SelectionBar({ count, allSelected, onToggleAll, onChangeBrand, onMoveToAccount, onClear }: SelectionBarProps) {
    return (
        <div className="pointer-events-none fixed inset-x-0 bottom-[calc(5.25rem+env(safe-area-inset-bottom))] z-30 flex justify-center px-2 sm:px-3 md:bottom-6 md:pl-[248px]">
            <div
                role="toolbar"
                aria-label="Selected transactions"
                className="rise pointer-events-auto flex items-center rounded-full bg-primary p-1 pl-3.5 text-[13px] text-primary-foreground shadow-float sm:gap-0.5 sm:p-1.5 sm:pl-4 sm:text-sm"
            >
                <span className="mr-0.5 font-semibold whitespace-nowrap tabular sm:mr-1" aria-live="polite">
                    {count} selected
                </span>
                <button
                    type="button"
                    onClick={onToggleAll}
                    className="h-9 rounded-full px-2 font-semibold whitespace-nowrap text-primary-foreground/70 transition-colors hover:text-primary-foreground sm:px-2.5"
                >
                    {allSelected ? 'Deselect all' : 'Select all'}
                </button>
                <Button onClick={onChangeBrand} className={onMoveToAccount ? `hidden sm:inline-flex ${action}` : action}>
                    Change brand
                </Button>
                {onMoveToAccount && (
                    <>
                        <Button onClick={onMoveToAccount} className={`hidden sm:ml-1 sm:inline-flex ${action}`}>
                            Move to account
                        </Button>
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button className={`sm:hidden ${action} has-[>svg]:px-3`}>
                                    Move
                                    <CaretUpIcon size={12} weight="bold" aria-hidden="true" />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent side="top" align="end" sideOffset={8} className="w-[200px]">
                                <DropdownMenuItem onSelect={onChangeBrand}>To another brand</DropdownMenuItem>
                                <DropdownMenuItem onSelect={onMoveToAccount}>To an account</DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </>
                )}
                {/* With everything selected, "Deselect all" already clears */}
                {!allSelected && (
                    <button
                        type="button"
                        onClick={onClear}
                        aria-label="Clear selection"
                        className="grid size-9 shrink-0 place-items-center rounded-full text-primary-foreground/70 transition-colors hover:text-primary-foreground"
                    >
                        <XIcon size={16} weight="bold" aria-hidden="true" />
                    </button>
                )}
            </div>
        </div>
    );
}
