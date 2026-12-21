import { useMemo, useState } from 'react';
import { CaretDownIcon } from '@phosphor-icons/react';

import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import CirclePackMetric from '@/components/Domain/CirclePackMetric';
import { cn } from '@/lib/utils';
import { periodDates, type Period } from './period';

// Every category and brand as bubbles, one tap away
export default function BubbleMap({ period, index }: { period: Period; index: number }) {
    const [open, setOpen] = useState(false);

    // The chart always needs a range; "All time" becomes everything up to today
    const dateRange = useMemo(() => periodDates(period) ?? { from: new Date(2000, 0, 1), to: new Date() }, [period]);

    return (
        <Collapsible open={open} onOpenChange={setOpen} className="rise" style={{ '--i': index } as React.CSSProperties}>
            <CollapsibleTrigger className="flex w-full items-center justify-between gap-3 rounded-2xl bg-card px-[18px] py-3.5 text-left shadow-card transition-colors duration-150 hover:bg-secondary/60">
                <span className="text-muted-foreground">
                    <b className="font-semibold text-foreground">Where everything went</b> · every category and brand as bubbles
                </span>
                <CaretDownIcon size={15} weight="bold" className={cn('shrink-0 text-muted-foreground transition-transform duration-200 ease-out-quint', open && 'rotate-180')} aria-hidden="true" />
            </CollapsibleTrigger>
            <CollapsibleContent>
                {open && (
                    <div className="mt-3.5">
                        <CirclePackMetric name="Where everything went" dateRange={dateRange} />
                    </div>
                )}
            </CollapsibleContent>
        </Collapsible>
    );
}
