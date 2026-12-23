import { amount } from '@/components/Wallet/format';
import { cn } from '@/lib/utils';
import { signedAmount } from './format';
import { GROUP_COLORS, type NetWorthSplit, type SplitSide } from './netWorthSplit';
import type { AccountGroupKey } from './types';

interface SideProps {
    label: string;
    figure: string;
    side: SplitSide;
    scale: number;
    // Its place in the bars' arrival
    row: number;
    onPick: (group: AccountGroupKey) => void;
}

// One side of the sum: its words and figure, its bar on the shared scale, and a legend that names each part
function Side({ label, figure, side, scale, row, onPick }: SideProps) {
    return (
        <div>
            <p className="flex items-baseline justify-between gap-3">
                <span className="text-[13px] text-muted-foreground">{label}</span>
                <span className="text-[15px] font-semibold font-rounded tabular">{figure}</span>
            </p>
            {/* The bar shows the legend's figures to the eye; the legend says them, and is what a keyboard reaches */}
            <div
                aria-hidden="true"
                className="grow-x mt-1.5 flex h-2.5 gap-0.5"
                style={{ width: `${(side.total / scale) * 100}%`, '--j': row } as React.CSSProperties}
            >
                {side.segments.map((segment) => (
                    <span
                        key={segment.group}
                        data-group={segment.group}
                        title={`${segment.label} ${amount(segment.shown)}`}
                        onClick={() => onPick(segment.group)}
                        className={cn(
                            'relative h-full min-w-1 cursor-pointer first:rounded-l-full last:rounded-r-full after:absolute after:inset-x-0 after:-inset-y-1.5',
                            GROUP_COLORS[segment.group],
                        )}
                        style={{ flex: `${segment.shown} 1 0%` }}
                    />
                ))}
            </div>
            <ul className="mt-2 flex flex-wrap gap-x-3.5 gap-y-1">
                {side.segments.map((segment) => (
                    <li key={segment.group}>
                        <button
                            type="button"
                            onClick={() => onPick(segment.group)}
                            className="inline-flex items-center gap-1.5 rounded-md text-[12.5px] text-muted-foreground transition-colors duration-150 hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                        >
                            <span aria-hidden="true" className={cn('size-2 shrink-0 rounded-full', GROUP_COLORS[segment.group])} />
                            {segment.label}
                            <span className="font-semibold text-foreground font-rounded tabular">{amount(segment.shown)}</span>
                        </button>
                    </li>
                ))}
            </ul>
        </div>
    );
}

// How net worth adds up: what's held and what's owed as two bars on one scale (the longer fills the width), each
// split by group, written out as a sum that comes to the headline. Tapping a part shows that group's accounts.
export default function NetWorthBars({ split, onPick }: { split: NetWorthSplit; onPick: (group: AccountGroupKey) => void }) {
    return (
        <div role="group" aria-label="How your net worth adds up" className="grid gap-3">
            {split.have && <Side label="You have" figure={amount(split.have.total)} side={split.have} scale={split.scale} row={0} onPick={onPick} />}
            {split.owe && (
                <Side label="You owe" figure={signedAmount(-split.owe.total)} side={split.owe} scale={split.scale} row={1} onPick={onPick} />
            )}
            <p className="flex items-baseline justify-between gap-3 border-t pt-2.5">
                <span className="text-[13px] font-semibold">Net worth</span>
                <span className="text-[15px] font-semibold font-rounded tabular">{signedAmount(split.net)}</span>
            </p>
        </div>
    );
}
