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
    door: Konventix.Registration.Data.DoorPhaseData | null = null,
) {
    return mount(OfferPrice, {
        props: {
            price: {
                unitAmountNet: '15',
                display,
            } as Konventix.Registration.Data.PriceDeclarationData,
            door,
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
        global: {
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    Object.entries(replace ?? {}).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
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

    describe('door phase (#823)', () => {
        const fee = {
            unitAmountNet: '10.00',
            unitAmountGross: '11.90',
            taxRate: '19.00',
            currency: 'EUR',
            smallBusinessScheme: false,
        };

        function door(inPhase: boolean) {
            return {
                startsAt: '2027-11-20T20:00:00+00:00',
                feeNet: '10.00',
                inPhase,
                feeEndPrice: fee,
            } as Konventix.Registration.Data.DoorPhaseData;
        }

        it('announces the fee in the display basis of the price before the phase', () => {
            const wrapper = mountPrice(
                { smallBusinessScheme: false, unitAmountGross: '53.55' },
                'gross',
                door(false),
            );

            expect(shown(wrapper)).toContain('From ');
            expect(shown(wrapper)).toContain('door sale: +11,90');
            expect(shown(wrapper)).not.toContain('incl. 11,90');
        });

        it('says what the amount includes in the phase', () => {
            const wrapper = mountPrice(
                { smallBusinessScheme: false },
                'net',
                door(true),
            );

            expect(shown(wrapper)).toContain('incl. 10,00');
            expect(shown(wrapper)).toContain('door fee');
        });

        it('prints the declared net fee when no end price exists', () => {
            const wrapper = mountPrice(null, 'net', {
                ...door(false),
                feeEndPrice: null,
            });

            expect(shown(wrapper)).toContain('+10,00');
        });

        it('prints nothing extra without a door phase', () => {
            expect(
                mountPrice({}).find('[data-test="door-phase-note"]').exists(),
            ).toBe(false);
        });
    });
});
