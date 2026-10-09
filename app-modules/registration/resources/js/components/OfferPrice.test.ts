// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
    getActiveLanguage: () => 'de',
}));

import OfferPrice from './OfferPrice.vue';

/**
 * #446: the event page printed "15 EURno VAT charged (§ 19 UStG)" — the
 * compiler dropped the line break between the currency and the note, and a
 * net price declared as "15" stood beside a shop price of "15.00".
 */
function mountPrice(
    endPrice: Partial<Konventix.Platform.Data.EndPriceData> | null,
    display: 'gross' | 'net' = 'gross',
) {
    return mount(OfferPrice, {
        props: {
            price: {
                unitAmountNet: '15',
                display,
            } as Konventix.Registration.Data.PriceDeclarationData,
            endPrice:
                endPrice === null
                    ? null
                    : ({
                          unitAmountNet: '15',
                          unitAmountGross: '15.00',
                          taxRate: '0',
                          currency: 'EUR',
                          smallBusinessScheme: true,
                          ...endPrice,
                      } as Konventix.Platform.Data.EndPriceData),
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

/** What a browser shows: runs of whitespace collapse to one space. */
function shown(wrapper: ReturnType<typeof mountPrice>): string {
    return wrapper.text().replace(/\s+/g, ' ');
}

describe('OfferPrice', () => {
    it('separates the currency from the §19 note', () => {
        expect(shown(mountPrice({}))).toBe(
            '15,00 € no VAT charged (§ 19 UStG)',
        );
    });

    it('prints a net amount with cents', () => {
        expect(shown(mountPrice({ smallBusinessScheme: false }, 'net'))).toBe(
            '15,00 € excl. VAT',
        );
    });

    it('keeps amount and currency on one line', () => {
        expect(mountPrice({}).find('.whitespace-nowrap').text()).toBe(
            '15,00\u00a0€',
        );
    });

    it('prints the declared net amount with cents when no end price is known', () => {
        expect(shown(mountPrice(null))).toBe('15,00 excl. VAT');
    });
});
