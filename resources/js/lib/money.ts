import { getActiveLanguage } from 'laravel-vue-i18n';
import { numberLocale } from '@/lib/numberLocale';

/**
 * A server money amount as the reader's language prints it ("15,00 €" in
 * German, "€15.00" in English). The amount is the server's decimal string and
 * goes into `Intl` as that string: no Number() conversion, no arithmetic on
 * money in the browser (#3). At least two decimals, up to four so a 4-decimal
 * net unit price is not rounded. An unknown currency code falls back to the
 * plain "amount CODE" form. Without a currency (an end price nobody could
 * compute yet) the bare number is still localised ("15,00").
 */
export function formatMoney(amount: string, currency?: string | null): string {
    try {
        return new Intl.NumberFormat(numberLocale(getActiveLanguage()), {
            ...(currency ? { style: 'currency', currency } : {}),
            minimumFractionDigits: 2,
            maximumFractionDigits: 4,
        }).format(
            // Intl.NumberFormat v3 formats a numeric string exactly; the
            // lib typings only know the StringNumericLiteral brand.
            amount as unknown as Intl.StringNumericLiteral,
        );
    } catch {
        return currency ? `${amount} ${currency}` : amount;
    }
}
