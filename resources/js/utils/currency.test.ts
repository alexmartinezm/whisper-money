import { describe, expect, it } from 'vitest';
import {
    formatAmountNumber,
    formatCompactAmount,
    formatCurrency,
    maskDigits,
    toMinorUnits,
} from './currency';

describe('formatCurrency', () => {
    it.each(['N/A', '---', '1!a', '', 'EURO'])(
        'falls back to a plain number with the code as text for %j',
        (code) => {
            expect(formatCurrency(123456, code, 'en-US')).toBe(
                `1,234.56${code ? '\u202F' + code : ''}`,
            );
        },
    );

    it('keeps the requested fraction digits in the fallback', () => {
        expect(formatCurrency(123456, 'N/A', 'en-US', 0, 0)).toBe(
            '1,235\u202FN/A',
        );
    });

    it('formats any three letters as a currency, known to Intl or not', () => {
        expect(formatCurrency(1000, 'nok', 'en-US')).toContain('NOK');
        expect(formatCurrency(1000, 'XYZ', 'en-US')).toContain('XYZ');
    });

    it('formats a basic USD amount', () => {
        expect(formatCurrency(1000, 'USD', 'en-US')).toBe('$10.00');
    });

    it('formats a USD amount with thousands separator', () => {
        expect(formatCurrency(1234567, 'USD', 'en-US')).toBe('$12,345.67');
    });

    it('formats a large amount without losing the thousands separator', () => {
        // This value (1234567 cents) used to produce incorrect output due to the
        // amountInCents / 100 * 100 floating-point round-trip in AmountDisplay.
        // 1234567 / 100 = 12345.67 (exact in IEEE 754)
        // But values like 12345.670000000002 caused Intl.NumberFormat to drop the separator.
        expect(formatCurrency(1234500, 'USD', 'en-US')).toBe('$12,345.00');
        expect(formatCurrency(10000000, 'USD', 'en-US')).toBe('$100,000.00');
        expect(formatCurrency(100000000, 'USD', 'en-US')).toBe('$1,000,000.00');
    });

    it('does not produce floating-point artifacts for amounts affected by the round-trip bug', () => {
        // These specific cent values trigger floating-point imprecision when divided and
        // multiplied back (i.e. n / 100 * 100 !== n exactly in IEEE 754), which previously
        // caused Intl.NumberFormat to format incorrectly.
        const problematicValues = [1234571, 9999901, 5000003, 123456789];

        for (const cents of problematicValues) {
            const formatted = formatCurrency(cents, 'USD', 'en-US');
            // The formatted string must contain a thousands separator for values >= $1,000
            if (cents >= 100000) {
                expect(
                    formatted,
                    `Expected thousands separator for ${cents} cents`,
                ).toContain(',');
            }
            // The formatted value must exactly match formatting the true decimal amount
            const expected = new Intl.NumberFormat('en-US', {
                style: 'currency',
                currency: 'USD',
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
            }).format(cents / 100);
            expect(formatted.replace(/\u202F/g, ' ')).toBe(
                expected.replace(/\s/g, ' '),
            );
        }
    });

    it('formats EUR with correct symbol', () => {
        expect(formatCurrency(1099, 'EUR', 'en-US')).toBe('€10.99');
    });

    it('formats zero correctly', () => {
        expect(formatCurrency(0, 'USD', 'en-US')).toBe('$0.00');
    });

    it('formats negative amounts', () => {
        expect(formatCurrency(-5050, 'USD', 'en-US')).toBe('-$50.50');
    });

    it('respects custom fraction digits', () => {
        expect(formatCurrency(100000, 'USD', 'en-US', 0, 0)).toBe('$1,000');
    });

    it('preserves two decimals for chart-style balance amounts', () => {
        expect(formatCurrency(164545, 'EUR', 'de-DE')).toBe('1.645,45\u202F€');
        expect(formatCurrency(164545, 'USD', 'en-US')).toBe('$1,645.45');
    });

    it('formats es-ES EUR 4-digit amounts with thousands separator', () => {
        // In some ICU/CLDR versions, es-ES uses useGrouping:'auto' which omits the thousands
        // separator for 4-digit numbers (1,000–9,999). We force useGrouping:'always' so that
        // 1.560,07 € is shown instead of 1560,07 €.
        const formatted = formatCurrency(156007, 'EUR', 'es-ES');
        expect(formatted).toContain('1.560');
    });

    it('formats es-ES EUR amounts between 1,000 and 9,999 with thousands separator', () => {
        const cases = [
            { cents: 156007, expectedInteger: '1.560' },
            { cents: 100001, expectedInteger: '1.000' },
            { cents: 999999, expectedInteger: '9.999' },
            { cents: 150000, expectedInteger: '1.500' },
        ];

        for (const { cents, expectedInteger } of cases) {
            const formatted = formatCurrency(cents, 'EUR', 'es-ES');
            expect(
                formatted,
                `Expected thousands separator for ${cents} cents in es-ES`,
            ).toContain(expectedInteger);
        }
    });
});

describe('formatCurrency across regions', () => {
    // The locale is a full region, not a language: the same Spanish reader
    // writes "1.234,56" in Madrid and "1,234.56" in Mexico City, and getting
    // that from the language alone is what this column exists to stop.
    it('separates a Mexican amount the Mexican way', () => {
        expect(formatCurrency(123456, 'MXN', 'es-MX')).toBe('$1,234.56');
        expect(formatCurrency(123456, 'EUR', 'es-ES')).toBe('1.234,56\u202F€');
    });

    it('keeps a British reader off American separators', () => {
        expect(formatCurrency(123456, 'USD', 'en-GB')).toBe('US$1,234.56');
        expect(formatCurrency(123456, 'USD', 'en-US')).toBe('$1,234.56');
    });

    it('groups thousands below ten thousand, which Spanish CLDR does not', () => {
        // Without `useGrouping: 'always'` this is "1234,56 €": es-ES only starts
        // grouping at 10,000. Dropping the option is the regression to watch.
        expect(formatCurrency(123456, 'EUR', 'es-ES')).toContain('1.234');
        expect(formatCurrency(123456, 'EUR', 'fr-FR')).toContain('1\u202F234');
    });
});

describe('toMinorUnits', () => {
    it('stores a major-unit amount in hundredths', () => {
        expect(toMinorUnits(3.99, 'EUR')).toBe(399);
        expect(toMinorUnits(-1234.5, 'USD')).toBe(-123450);
    });

    it('rounds a fraction the stored scale cannot hold', () => {
        expect(toMinorUnits(0.015, 'EUR')).toBe(2);
        expect(toMinorUnits(10.004, 'EUR')).toBe(1000);
    });
});

describe('maskDigits', () => {
    it('hides every figure and keeps the symbol and separators', () => {
        expect(maskDigits('€1,234.56')).toBe('€*,***.**');
    });

    // A locale that writes its own digits must not slip past privacy mode.
    it('hides non-ASCII digits too', () => {
        const formatted = formatCurrency(123456, 'EGP', 'ar-EG');

        expect(maskDigits(formatted)).not.toMatch(/\p{Nd}/u);
    });
});

describe('formatAmountNumber', () => {
    it('formats the bare number in hundredths, two digits unless asked', () => {
        expect(formatAmountNumber(123456, 'EUR', 'en-US')).toBe('1,234.56');
        expect(formatAmountNumber(123456, 'EUR', 'en-US', 0)).toBe('1,235');
    });

    it('takes a code that is not a currency without throwing', () => {
        expect(formatAmountNumber(123456, 'N/A', 'en-US')).toBe('1,234.56');
    });
});

describe('formatCompactAmount', () => {
    it('formats a short tick, with the symbol when asked', () => {
        expect(formatCompactAmount(1234500, 'EUR', 'en-US')).toBe('12K');
        expect(formatCompactAmount(1234500, 'EUR', 'en-US', true)).toBe('€12K');
    });

    it('puts a code that is not a currency after the number as text', () => {
        expect(formatCompactAmount(1234500, 'N/A', 'en-US', true)).toBe(
            '12K\u202FN/A',
        );
        expect(formatCompactAmount(1234500, 'N/A', 'en-US')).toBe('12K');
    });
});
