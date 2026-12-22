import { amount, currencyName, isForeign, mainCurrency, money, moneyIn, toAmount } from '../format';

describe('Wallet format helpers', () => {
    beforeEach(() => {
        window.AppCurrency = 'AED';
    });

    it('reads number_format()ed strings as numbers', () => {
        expect(toAmount('1,234.50')).toBe(1234.5);
        expect(toAmount(null)).toBe(0);
        expect(toAmount('not a number')).toBe(0);
    });

    it('formats whole amounts with thousands separators', () => {
        expect(amount(9486)).toBe('9,486');
        expect(amount('2,310')).toBe('2,310');
        expect(amount(10284.99)).toBe('10,285');
    });

    it('keeps the requested decimals', () => {
        expect(amount(312.4, 2)).toBe('312.40');
    });

    it('prefixes the app currency', () => {
        expect(money(9486)).toBe('AED 9,486');
        expect(money(64.25, 2)).toBe('AED 64.25');
    });

    it('says an amount in a currency of its own', () => {
        expect(moneyIn(18400, 'USD', 2)).toBe('USD 18,400.00');
        expect(moneyIn('1,250', 'KWD')).toBe('KWD 1,250');
        expect(moneyIn(12, null)).toBe('12');
    });

    it('tells an account in another currency from one in the app’s', () => {
        expect(mainCurrency()).toBe('AED');
        expect(isForeign('USD')).toBe(true);
        expect(isForeign('AED')).toBe(false);
        // No currency means the app's
        expect(isForeign(undefined)).toBe(false);
        expect(isForeign(null)).toBe(false);
        expect(isForeign('USD', 'USD')).toBe(false);
        // Without a main currency nothing can be told apart
        expect(isForeign('USD', '')).toBe(false);
    });

    it('names a currency, or nothing when it can’t', () => {
        expect(currencyName('KWD')).toBe('Kuwaiti Dinar');
        expect(currencyName('USD')).toBe('US Dollar');
        expect(currencyName('ZZZ')).toBeNull();
    });
});
