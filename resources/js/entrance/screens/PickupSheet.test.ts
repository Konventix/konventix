// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { t } from '../lib/i18n';
import type { PickupResult, PickupView } from '../lib/pickup';
import { DeviceRejectedError, EntranceApiError } from '../lib/sync';
import type { EntranceApi } from '../lib/sync';
import PickupSheet from './PickupSheet.vue';

/**
 * The door's pickup mode end to end on the screen (ADR-0087 point 6): scan or
 * type a code, see the lines, choose units, confirm the age, hand over, see
 * the result — with the server faked, so what is sent is what is asserted.
 */
function order(over: Partial<PickupView> = {}): PickupView {
    return {
        pickupCode: 'ABCD-EFGH',
        orderReference: '7K3M9Q2X',
        buyerName: 'Erika Musterfrau',
        ticketCheckedIn: true,
        lines: [
            {
                orderLineId: 'mate',
                label: 'Club Mate',
                quantity: 6,
                handedOverQuantity: 0,
                creditedQuantity: 0,
                leftQuantity: 6,
                prepared: true,
                minimumAge: null,
            },
            {
                orderLineId: 'beer',
                label: 'Bier',
                quantity: 2,
                handedOverQuantity: 0,
                creditedQuantity: 0,
                leftQuantity: 2,
                prepared: false,
                minimumAge: 16,
            },
        ],
        open: true,
        minimumAge: 16,
        ...over,
    };
}

function fakeApi() {
    return {
        lookupPickup: vi.fn(),
        handOverPickup: vi.fn(),
    };
}

function mountSheet(
    api: ReturnType<typeof fakeApi>,
    props: Record<string, unknown> = {},
) {
    return mount(PickupSheet, {
        attachTo: document.body,
        props: {
            api: api as unknown as EntranceApi,
            online: true,
            operator: { operator_label: 'Kai' },
            scanned: null,
            covered: false,
            ...props,
        },
        global: { mocks: { $t: t } },
    });
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('PickupSheet', () => {
    it('looks up a typed code, hands over part of a line with the seen state, and shows what is left', async () => {
        const api = fakeApi();
        api.lookupPickup.mockResolvedValue(order());
        const after = order({
            lines: [
                { ...order().lines[0], handedOverQuantity: 2, leftQuantity: 4 },
                order().lines[1],
            ],
        });
        api.handOverPickup.mockResolvedValue({
            handedOver: true,
            refusal: null,
            message: null,
            units: 2,
            order: after,
        } satisfies PickupResult);
        const sheet = mountSheet(api);

        await sheet.get('[data-test="pickup-code"]').setValue('abcd efgh');
        await sheet.get('form').trigger('submit');
        await flushPromises();

        expect(api.lookupPickup).toHaveBeenCalledWith(
            'abcd efgh',
            { operator_label: 'Kai' },
            expect.any(AbortSignal),
        );
        expect(sheet.get('[data-test="pickup-order"]').text()).toContain(
            'Erika Musterfrau holds the ticket and is checked in.',
        );
        expect(sheet.get('[data-test="pickup-order"]').text()).toContain(
            'whoever shows the code collects',
        );

        // Everything left is chosen at first; take the beer out and four Mate back.
        const beer = sheet.get('[data-test="pickup-line-beer"]');
        await beer.get('[data-test="pickup-less"]').trigger('click');
        await beer.get('[data-test="pickup-less"]').trigger('click');
        const mate = sheet.get('[data-test="pickup-line-mate"]');

        for (let i = 0; i < 4; i++) {
            await mate.get('[data-test="pickup-less"]').trigger('click');
        }

        // No 16+ line goes out now, so no age check is asked.
        expect(sheet.find('[data-test="pickup-age"]').exists()).toBe(false);
        expect(sheet.get('[data-test="pickup-hand-over"]').text()).toContain(
            '(2)',
        );

        await sheet.get('[data-test="pickup-hand-over"]').trigger('click');
        await flushPromises();

        expect(api.handOverPickup).toHaveBeenCalledWith({
            operator_label: 'Kai',
            code: 'ABCD-EFGH',
            lines: [{ order_line_id: 'mate', quantity: 2, handed_over: 0 }],
            age_confirmed: false,
        });
        expect(sheet.get('[data-test="pickup-success"]').text()).toBe(
            '2 handed over.',
        );
        expect(sheet.get('[data-test="pickup-line-mate"]').text()).toContain(
            'Left: 4',
        );
        // The line moved: the choice starts again at everything left.
        expect(
            sheet
                .get(
                    '[data-test="pickup-line-mate"] [data-test="pickup-quantity"]',
                )
                .text(),
        ).toBe('4');
    });

    it('asks for the age check before a 16+ line goes out, and sends the confirmation', async () => {
        const api = fakeApi();
        api.lookupPickup.mockResolvedValue(order());
        api.handOverPickup.mockResolvedValue({
            handedOver: true,
            refusal: null,
            message: null,
            units: 8,
            order: order({ open: false }),
        } satisfies PickupResult);
        const sheet = mountSheet(api, {
            scanned: { code: 'KVXP1.ABCD-EFGH', seq: 1 },
        });
        await flushPromises();

        // The scan that opened the sheet was looked up straight away.
        expect(api.lookupPickup).toHaveBeenCalledWith(
            'KVXP1.ABCD-EFGH',
            expect.anything(),
            expect.any(AbortSignal),
        );
        expect(sheet.get('[data-test="pickup-age"]').text()).toContain(
            'at least 16 years old',
        );
        expect(
            sheet.get('[data-test="pickup-hand-over"]').attributes('disabled'),
        ).toBeDefined();

        await sheet.get('[data-test="pickup-age"] input').setValue(true);
        await sheet.get('[data-test="pickup-hand-over"]').trigger('click');
        await flushPromises();

        expect(api.handOverPickup.mock.calls[0][0]).toMatchObject({
            age_confirmed: true,
            lines: [
                { order_line_id: 'mate', quantity: 6, handed_over: 0 },
                { order_line_id: 'beer', quantity: 2, handed_over: 0 },
            ],
        });
        expect(sheet.find('[data-test="pickup-complete"]').exists()).toBe(true);
        expect(sheet.find('[data-test="pickup-hand-over"]').exists()).toBe(
            false,
        );
    });

    it('shows a refusal in its own words and replaces a stale order with the one the server sent', async () => {
        const api = fakeApi();
        api.lookupPickup.mockResolvedValue(
            order({ minimumAge: null, lines: [order().lines[0]] }),
        );
        api.handOverPickup.mockResolvedValue({
            handedOver: false,
            refusal: 'changed',
            message: 'Diese Bestellung hat sich inzwischen geändert.',
            units: 0,
            order: order({
                minimumAge: null,
                lines: [
                    {
                        ...order().lines[0],
                        handedOverQuantity: 6,
                        leftQuantity: 0,
                    },
                ],
                open: false,
            }),
        } satisfies PickupResult);
        const sheet = mountSheet(api);

        await sheet.get('[data-test="pickup-code"]').setValue('ABCD-EFGH');
        await sheet.get('form').trigger('submit');
        await flushPromises();
        await sheet.get('[data-test="pickup-hand-over"]').trigger('click');
        await flushPromises();

        expect(sheet.get('[data-test="pickup-problem"]').text()).toContain(
            'This order changed in the meantime.',
        );
        expect(sheet.find('[data-test="pickup-complete"]').exists()).toBe(true);
    });

    it('says an unknown code is unknown and does not ask the server about half a code', async () => {
        const api = fakeApi();
        api.lookupPickup.mockRejectedValue(new EntranceApiError('nope', 404));
        const sheet = mountSheet(api);

        await sheet.get('[data-test="pickup-code"]').setValue('ABCD');
        await sheet.get('form').trigger('submit');
        await flushPromises();

        expect(api.lookupPickup).not.toHaveBeenCalled();
        expect(
            sheet.get('[data-test="pickup-look-up"]').attributes('disabled'),
        ).toBeDefined();

        await sheet.get('[data-test="pickup-code"]').setValue('ZZZZ-ZZZZ');
        await sheet.get('form').trigger('submit');
        await flushPromises();

        expect(sheet.get('[data-test="pickup-problem"]').text()).toContain(
            'No paid pickup order has this code at this event.',
        );
        expect(sheet.find('[data-test="pickup-order"]').exists()).toBe(false);
    });

    it('does nothing offline and says so', async () => {
        const api = fakeApi();
        const sheet = mountSheet(api, { online: false });

        await sheet.get('[data-test="pickup-code"]').setValue('ABCD-EFGH');
        await sheet.get('form').trigger('submit');
        await flushPromises();

        expect(api.lookupPickup).not.toHaveBeenCalled();
        expect(sheet.text()).toContain('Pickups need a connection');
    });

    it('hands a rejected device up instead of showing an error', async () => {
        const api = fakeApi();
        api.lookupPickup.mockRejectedValue(new DeviceRejectedError('tok'));
        const sheet = mountSheet(api);

        await sheet.get('[data-test="pickup-code"]').setValue('ABCD-EFGH');
        await sheet.get('form').trigger('submit');
        await flushPromises();

        expect(sheet.emitted('deviceRejected')).toEqual([['tok']]);
    });

    it('forgets the order for the next guest and when the page is hidden', async () => {
        const api = fakeApi();
        api.lookupPickup.mockResolvedValue(order());
        const sheet = mountSheet(api, {
            scanned: { code: 'KVXP1.ABCD-EFGH', seq: 1 },
        });
        await flushPromises();

        await sheet.get('[data-test="pickup-next"]').trigger('click');

        expect(sheet.find('[data-test="pickup-order"]').exists()).toBe(false);
        expect(
            (sheet.get('[data-test="pickup-code"]').element as HTMLInputElement)
                .value,
        ).toBe('');

        // A second scan of the same code while the sheet is up is a new lookup.
        await sheet.setProps({ scanned: { code: 'KVXP1.ABCD-EFGH', seq: 2 } });
        await flushPromises();

        expect(api.lookupPickup).toHaveBeenCalledTimes(2);
        expect(sheet.text()).toContain('Erika Musterfrau');

        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => 'hidden',
        });
        document.dispatchEvent(new Event('visibilitychange'));
        await flushPromises();

        expect(sheet.text()).not.toContain('Erika Musterfrau');

        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => 'visible',
        });
    });
});
