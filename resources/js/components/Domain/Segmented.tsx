import { useRef } from 'react';

import { cn } from '@/lib/utils';

interface SegmentedProps<T extends string> {
    options: { value: T; label: string }[];
    value: T;
    onChange: (value: T) => void;
    label: string;
    className?: string;
}

// One of a few, across the full width: Expense | Income at the top of Add by hand. Each option takes an
// equal share, so a third (Transfer) fits without changes. The ink thumb slides to the one chosen.
export default function Segmented<T extends string>({ options, value, onChange, label, className }: SegmentedProps<T>) {
    const buttons = useRef<(HTMLButtonElement | null)[]>([]);
    const index = Math.max(
        0,
        options.findIndex((option) => option.value === value),
    );

    // Arrow keys move the choice, as in any radio group
    const onKeyDown = (event: React.KeyboardEvent) => {
        const step = event.key === 'ArrowRight' || event.key === 'ArrowDown' ? 1 : event.key === 'ArrowLeft' || event.key === 'ArrowUp' ? -1 : 0;
        if (step === 0) return;

        event.preventDefault();
        const next = (index + step + options.length) % options.length;
        onChange(options[next].value);
        buttons.current[next]?.focus();
    };

    return (
        <div
            role="radiogroup"
            aria-label={label}
            onKeyDown={onKeyDown}
            className={cn('relative grid auto-cols-fr grid-flow-col rounded-full bg-secondary p-[3px]', className)}
        >
            <span
                aria-hidden="true"
                className="absolute inset-y-[3px] left-[3px] rounded-full bg-primary transition-transform duration-300 ease-out-quint motion-reduce:transition-none"
                style={{ width: `calc((100% - 6px) / ${options.length})`, transform: `translateX(${index * 100}%)` }}
            />
            {options.map((option, i) => {
                const chosen = option.value === value;

                return (
                    <button
                        key={option.value}
                        ref={(element) => {
                            buttons.current[i] = element;
                        }}
                        type="button"
                        role="radio"
                        aria-checked={chosen}
                        tabIndex={chosen ? 0 : -1}
                        onClick={() => onChange(option.value)}
                        className={cn(
                            'relative h-9 rounded-full px-3 text-[13.5px] font-semibold transition-colors duration-200 ease-out-quint focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none',
                            chosen ? 'text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {option.label}
                    </button>
                );
            })}
        </div>
    );
}
