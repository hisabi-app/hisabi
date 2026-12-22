import { cn } from '@/lib/utils';

interface RangeControlProps<T extends string> {
    options: { value: T; label: string }[];
    value: T;
    onChange: (value: T) => void;
    label: string;
}

// How far back a chart looks: 1M / 6M / 1Y / All, like the Insights period control
export default function RangeControl<T extends string>({ options, value, onChange, label }: RangeControlProps<T>) {
    return (
        <div role="group" aria-label={label} className="inline-flex shrink-0 rounded-full bg-card p-[3px] shadow-card ring-1 ring-border ring-inset">
            {options.map((option) => (
                <button
                    key={option.value}
                    type="button"
                    aria-pressed={value === option.value}
                    onClick={() => onChange(option.value)}
                    className={cn(
                        'rounded-full px-3 py-1 text-[12.5px] font-semibold transition-colors duration-200 ease-out-quint focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none',
                        value === option.value ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                    )}
                >
                    {option.label}
                </button>
            ))}
        </div>
    );
}
