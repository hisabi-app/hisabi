import { getAppCurrency } from '@/Utils';

// Amounts arrive as numbers or number_format()'ed strings ("1,234.50")
export const toAmount = (value: number | string | null | undefined): number => {
    const parsed = Number(String(value ?? 0).replace(/,/g, ''));

    return Number.isFinite(parsed) ? parsed : 0;
};

const formatters = new Map<number, Intl.NumberFormat>();

// 9486 → "9,486", with decimals → "312.40"
export const amount = (value: number | string, decimals = 0): string => {
    if (!formatters.has(decimals)) {
        formatters.set(decimals, new Intl.NumberFormat('en-US', { minimumFractionDigits: decimals, maximumFractionDigits: decimals }));
    }

    return formatters.get(decimals)!.format(toAmount(value));
};

// 9486 → "AED 9,486"
export const money = (value: number | string, decimals = 0): string => `${getAppCurrency() ?? ''} ${amount(value, decimals)}`.trim();

// The app's own currency: every total, budget and chart is in it
export const mainCurrency = (): string => getAppCurrency() ?? '';

// An account in another currency than the app's; one without a currency is in the app's
export const isForeign = (currency: string | null | undefined, main: string = mainCurrency()): boolean =>
    Boolean(currency && main && currency !== main);

// An amount in a currency of its own: 18400 in USD → "USD 18,400.00" (money() is always the app's)
export const moneyIn = (value: number | string, currency: string | null | undefined, decimals = 0): string =>
    `${currency ?? ''} ${amount(value, decimals)}`.trim();

// "Kuwaiti Dinar" for KWD, as the browser names it; null when it can't
export const currencyName = (code: string): string | null => {
    try {
        const name = new Intl.DisplayNames(['en'], { type: 'currency' }).of(code);

        return name && name !== code ? name : null;
    } catch {
        return null;
    }
};

// Props for an element that rises in as part of a page's arrival
export const rise = (index: number) => ({
    className: 'rise',
    style: { '--i': index } as React.CSSProperties,
});
