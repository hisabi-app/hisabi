import { differenceInCalendarDays, format, parseISO } from 'date-fns';

import ChartTip, { nearest, useChartHover } from '@/components/Wallet/ChartTip';
import { useSize } from '@/hooks/useSize';
import { signedAmount } from './format';
import type { BalancePoint } from './types';

interface BalanceChartProps {
    points: BalancePoint[];
    // For screen readers: "Net worth at each month end"
    label: string;
    currency: string;
    // A debt's line is what's owed, so the tip says so
    owed?: boolean;
}

// A thin ink line of balances over time, with the value under the pointer. Needs two points or more.
export default function BalanceChart({ points, label, currency, owed = false }: BalanceChartProps) {
    // Drawn at the width it's shown at, so the labels stay 11px on a phone too
    const [ref, size] = useSize<HTMLDivElement>();
    const W = Math.max(320, Math.round(size.width) || 760);
    const H = 170;
    const L = 46;
    const R = W - 20;
    const T = 14;
    const B = 140;
    const values = points.map((point) => point.value);
    const min = Math.min(...values);
    const max = Math.max(...values);
    const pad = (max - min || Math.abs(max) || 1) * 0.15;
    const lo = min - pad;
    const hi = max + pad;
    const x = (i: number) => L + (points.length === 1 ? 0 : (i / (points.length - 1)) * (R - L));
    const y = (value: number) => B - ((value - lo) / (hi - lo)) * (B - T);
    const line = points.map((point, i) => `${i ? 'L' : 'M'}${x(i).toFixed(1)} ${y(point.value).toFixed(1)}`).join(' ');
    const area = `${line} L${x(points.length - 1)} ${B} L${x(0)} ${B} Z`;
    const ticks = [0, 1, 2, 3].map((i) => lo + ((hi - lo) * (i + 0.5)) / 4);
    // A decimal once the ticks sit less than a thousand apart, so no two read the same
    const short = (value: number) => {
        const text = Math.abs(value) >= 1000 ? `${(Math.abs(value) / 1000).toFixed(hi - lo < 4000 ? 1 : 0)}k` : String(Math.round(Math.abs(value)));

        return value < 0 && text !== '0' ? `−${text}` : text;
    };
    // Days for a few months, months for a year, months and years beyond
    const span = differenceInCalendarDays(parseISO(points[points.length - 1].date), parseISO(points[0].date));
    const tickFormat = span <= 200 ? 'd MMM' : span <= 400 ? 'MMM' : 'MMM yyyy';
    // About seven dates along the bottom (four on a phone), however long the series
    const every = Math.ceil(points.length / (W < 560 ? 4 : 7));
    const { index: hovered, svgProps } = useChartHover(W, points.length, (pointerX) => nearest(pointerX, L, R, points.length));

    return (
        <div ref={ref} className="relative">
            <svg viewBox={`0 0 ${W} ${H}`} className="block h-auto w-full overflow-visible" role="img" aria-label={label} {...svgProps}>
                {ticks.map((tick) => (
                    <g key={tick}>
                        <line x1={L} x2={R} y1={y(tick)} y2={y(tick)} stroke="var(--border)" />
                        <text x={L - 8} y={y(tick) + 4} textAnchor="end" fontSize="11" fill="var(--muted-foreground)">
                            {short(tick)}
                        </text>
                    </g>
                ))}
                {points.map((point, i) =>
                    i % every === 0 ? (
                        <text key={point.date} x={x(i)} y={B + 20} textAnchor="middle" fontSize="11" fill="var(--muted-foreground)">
                            {format(parseISO(point.date), tickFormat)}
                        </text>
                    ) : null,
                )}
                <path className="fade-in-late" d={area} fill="oklch(0.2 0.004 286 / 0.05)" />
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
                {hovered !== null && <line x1={x(hovered)} x2={x(hovered)} y1={T} y2={B} stroke="var(--muted-foreground)" strokeOpacity="0.35" />}
                <circle
                    className="fade-in-late"
                    cx={x(points.length - 1)}
                    cy={y(values[values.length - 1])}
                    r="5"
                    fill="var(--foreground)"
                    stroke="var(--card)"
                    strokeWidth="2"
                />
                {hovered !== null && (
                    <circle cx={x(hovered)} cy={y(points[hovered].value)} r="5" fill="var(--foreground)" stroke="var(--card)" strokeWidth="2" />
                )}
            </svg>
            {hovered !== null && (
                <ChartTip x={x(hovered)} y={y(points[hovered].value)} width={W} height={H}>
                    <span className="text-background/70">{format(parseISO(points[hovered].date), 'd MMM yyyy')}</span>
                    <b className="text-[13px] font-bold font-rounded tabular">
                        {owed ? 'Owed ' : ''}
                        {currency} {signedAmount(points[hovered].value, 2)}
                    </b>
                </ChartTip>
            )}
        </div>
    );
}
