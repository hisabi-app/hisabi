import { addDays, differenceInCalendarDays, format, parseISO } from 'date-fns';

import ChartTip, { nearest, useChartHover } from '@/components/Wallet/ChartTip';
import { amount, money, toAmount } from '@/components/Wallet/format';
import type { Goal, GoalDetail } from '@/Utils/goals';

const PACE = 'oklch(0.75 0.005 286)';

// What the goal's categories held day by day (solid) against the steady pace from where they started to
// the amount on the last day (dashed), across the goal's whole span
export default function GoalChart({ goal, running }: { goal: Goal; running: GoalDetail['running'] }) {
    const W = 340;
    const H = 110;
    const L = 2;
    const R = 300;
    const T = 10;
    const B = H - 14;
    const start = parseISO(goal.starts_on);
    const days = Math.max(2, differenceInCalendarDays(parseISO(goal.due_on), start) + 1);
    const totals = running.totals.map(toAmount);
    const offset = differenceInCalendarDays(parseISO(running.from), start);
    const target = toAmount(goal.amount);
    const from = toAmount(goal.start_balance);
    const values = [target, from, ...totals];
    const low = Math.min(0, ...values);
    const high = Math.max(...values) * 1.05 || 1;
    const x = (day: number) => L + (day / (days - 1)) * (R - L);
    const y = (value: number) => B - ((value - low) / (high - low)) * (B - T);
    const line = totals.map((value, i) => `${i ? 'L' : 'M'}${x(offset + i).toFixed(1)} ${y(value).toFixed(1)}`).join(' ');
    const lastDay = offset + totals.length - 1;

    // Hovering a day shows what the categories held then
    const { index, svgProps } = useChartHover(W, days, (pointerX) => nearest(pointerX, L, R, days));
    const hovered = index !== null && index >= offset && index <= lastDay ? index : null;

    return (
        <div className="relative">
            <svg
                viewBox={`0 0 ${W} ${H}`}
                className="block h-auto w-full overflow-visible"
                role="img"
                aria-label={`Progress toward ${money(target)} ${format(parseISO(goal.due_on), 'd MMM yyyy')}`}
                {...svgProps}
            >
                <line x1={L} x2={R} y1={B} y2={B} stroke="var(--border)" />
                <line className="fade-in-late" x1={x(0)} y1={y(from)} x2={x(days - 1)} y2={y(target)} stroke={PACE} strokeWidth="2" strokeDasharray="4 4" />
                {hovered !== null && <line x1={x(hovered)} x2={x(hovered)} y1={T} y2={B} stroke="var(--muted-foreground)" strokeOpacity="0.35" />}
                {totals.length > 1 && (
                    <path
                        className="line-draw"
                        pathLength={1}
                        d={line}
                        fill="none"
                        stroke="var(--foreground)"
                        strokeWidth="2.5"
                        strokeLinejoin="round"
                        strokeLinecap="round"
                    />
                )}
                <g className="fade-in-late">
                    {totals.length > 0 && <circle cx={x(lastDay)} cy={y(totals[totals.length - 1])} r="3.5" fill="var(--foreground)" stroke="var(--card)" strokeWidth="1.5" />}
                    <circle cx={x(days - 1)} cy={y(target)} r="3" fill="var(--foreground)" />
                    <text x={x(days - 1)} y={y(target) - 7} textAnchor="end" fontSize="9" fontWeight="700" fill="var(--muted-foreground)">
                        {amount(target)} · {format(parseISO(goal.due_on), 'd MMM')}
                    </text>
                    <text x={L} y={H - 2} fontSize="9" fill="var(--muted-foreground)">
                        {format(start, 'd MMM')}
                    </text>
                </g>
                {hovered !== null && <circle cx={x(hovered)} cy={y(totals[hovered - offset])} r="3.5" fill="var(--foreground)" stroke="var(--card)" strokeWidth="1.5" />}
            </svg>
            {hovered !== null && (
                <ChartTip x={x(hovered)} y={y(totals[hovered - offset])} width={W} height={H}>
                    <span className="grid grid-cols-[auto_auto] items-baseline gap-x-3">
                        <span className="text-background/70">By {format(addDays(start, hovered), 'd MMM')}</span>
                        <b className="text-right text-[13px] font-bold font-rounded tabular">{money(totals[hovered - offset])}</b>
                    </span>
                </ChartTip>
            )}
        </div>
    );
}
