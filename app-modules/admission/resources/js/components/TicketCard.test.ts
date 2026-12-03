// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { glitterMask, loadLogoMark, overprintMask } from './holoSticker';
import TicketCard from './TicketCard.vue';
import TicketHolderBand from './TicketHolderBand.vue';

const page = vi.hoisted(() => ({
    props: {
        brand: {
            name: 'SXLAN',
            logoUrl: null as string | null,
            logoDarkUrl: null as string | null,
        },
    },
}));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

/** A logo the browser would fetch: an image blob, decoded at 160 × 144. */
function serveLogo(type = 'image/png'): ReturnType<typeof vi.fn> {
    const fetch = vi.fn().mockResolvedValue({
        ok: true,
        blob: async () => new Blob(['logo'], { type }),
    });
    vi.stubGlobal('fetch', fetch);
    vi.stubGlobal(
        'Image',
        class {
            naturalWidth = 160;
            naturalHeight = 144;
            onload: (() => void) | null = null;
            onerror: (() => void) | null = null;
            set src(_: string) {
                queueMicrotask(() => this.onload?.());
            }
        },
    );

    return fetch;
}

function printOf(element: Element): string {
    return decodeURIComponent(
        (element as HTMLElement).style.getPropertyValue('--holo-print'),
    );
}

afterEach(() => {
    vi.unstubAllGlobals();
    page.props.brand.logoUrl = null;
    page.props.brand.logoDarkUrl = null;
});

/**
 * #824: the foil is one decorative layer on the card, absent on a dead
 * ticket and never an accessibility node; the scan code's box sits above it;
 * the collector number is printed under the door code.
 */
describe('TicketCard', () => {
    it('draws a hidden, inert holographic layer and keeps the bands', () => {
        const wrapper = mount(TicketCard, {
            slots: { default: '<p data-test="band">band</p>' },
            attrs: { 'aria-label': 'Ticket' },
        });

        const layer = wrapper.find('.ticket-holo');

        expect(layer.exists()).toBe(true);
        expect(layer.attributes('aria-hidden')).toBe('true');
        expect(layer.text()).toBe('');
        expect(wrapper.find('[data-test="band"]').exists()).toBe(true);
        expect(wrapper.element.tagName).toBe('ARTICLE');
        expect(wrapper.attributes('aria-label')).toBe('Ticket');
    });

    it('overprints the foil with the event mark and the brand name, like a holo sticker', () => {
        const wrapper = mount(TicketCard, { props: { eventMark: 'sx32' } });
        const print = decodeURIComponent(
            (wrapper.element as HTMLElement).style.getPropertyValue(
                '--holo-print',
            ),
        );

        expect(wrapper.find('.holo-print').exists()).toBe(true);
        expect(wrapper.find('.holo-glitter-pool').exists()).toBe(true);
        expect(print).toContain('>SX32</text>');
        expect(print).toContain('>SXLAN</text>');
    });

    it('scatters the same glitter on every render', () => {
        const tile = decodeURIComponent(glitterMask());

        expect(glitterMask()).toBe(glitterMask());
        expect(glitterMask(7)).not.toBe(glitterMask());
        expect(tile.match(/<circle /g)).toHaveLength(90);
        expect(overprintMask(null, null)).toBe('none');
    });

    it('escapes what it prints and prints nothing without marks', () => {
        const escaped = mount(TicketCard, { props: { eventMark: "a<b'c" } });
        const print = decodeURIComponent(
            (escaped.element as HTMLElement).style.getPropertyValue(
                '--holo-print',
            ),
        );

        expect(print).toContain('A&lt;B&apos;C');
        expect(print).not.toContain("A<B'C");
    });

    it('gives a revoked ticket no foil', () => {
        const wrapper = mount(TicketCard, { props: { holo: false } });

        expect(wrapper.find('.ticket-holo').exists()).toBe(false);
    });

    it('prints the brand logo beside the event mark once it is loaded', async () => {
        page.props.brand.logoUrl = '/media/logo';
        const fetch = serveLogo();
        const wrapper = mount(TicketCard, { props: { eventMark: 'sx32' } });

        // While the logo loads, only the mark: no name that then jumps to a logo.
        expect(printOf(wrapper.element)).toContain('>SX32</text>');
        expect(printOf(wrapper.element)).not.toContain('SXLAN');

        await vi.waitFor(() =>
            expect(printOf(wrapper.element)).toContain(
                "<image href='data:image/png;base64,",
            ),
        );
        expect(fetch).toHaveBeenCalledWith('/media/logo', {
            credentials: 'same-origin',
        });
        expect(printOf(wrapper.element)).toContain('>SX32</text>');
        expect(printOf(wrapper.element)).not.toContain('SXLAN');
    });

    it('falls back to the brand name when the logo cannot be used', async () => {
        page.props.brand.logoUrl = '/media/logo';
        serveLogo('text/html');
        const wrapper = mount(TicketCard, { props: { eventMark: 'sx32' } });

        await vi.waitFor(() =>
            expect(printOf(wrapper.element)).toContain('>SXLAN</text>'),
        );
        expect(printOf(wrapper.element)).not.toContain('<image');
    });

    it('fetches nothing for a revoked ticket', () => {
        page.props.brand.logoUrl = '/media/logo';
        const fetch = serveLogo();
        mount(TicketCard, { props: { holo: false } });

        expect(fetch).not.toHaveBeenCalled();
    });
});

describe('holo sticker overprint', () => {
    it('sizes the logo by its own shape and keeps a wide one inside the tile', () => {
        const square = decodeURIComponent(
            overprintMask('sx32', 'SXLAN', {
                src: 'data:image/png;base64,AA',
                ratio: 1,
            }),
        );
        const wide = decodeURIComponent(
            overprintMask('sx32', 'SXLAN', {
                src: 'data:image/png;base64,AA',
                ratio: 6,
            }),
        );

        expect(square).toContain("width='40.0' height='40'");
        expect(wide).toContain("width='100.0' height='40'");
        expect(square).not.toContain('SXLAN');
    });

    it('loads no logo without an address, on a failed fetch or a file too large', async () => {
        expect(await loadLogoMark(null)).toBeNull();

        vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')));
        expect(await loadLogoMark('/media/logo')).toBeNull();

        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({
                ok: true,
                blob: async () =>
                    new Blob([new Uint8Array(300 * 1024)], {
                        type: 'image/png',
                    }),
            }),
        );
        expect(await loadLogoMark('/media/logo')).toBeNull();

        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false }));
        expect(await loadLogoMark('/media/logo')).toBeNull();
    });

    it('hands back the logo as a data URL with its proportions', async () => {
        serveLogo();
        const mark = await loadLogoMark('/media/logo');

        expect(mark?.src.startsWith('data:image/png;base64,')).toBe(true);
        expect(mark?.ratio).toBeCloseTo(160 / 144);
    });
});

describe('TicketHolderBand, collector number', () => {
    const props = {
        qrSvg: '<svg></svg>',
        doorCode: 'ABCD-1234',
        holderUsername: null,
        role: 'visitor',
        validRange: 'All event days',
        seatLabel: null,
        checkedIn: false,
    };
    const global = { mocks: { $t: (key: string) => key } };

    it('prints the number and lifts the QR box above the sheen', () => {
        const wrapper = mount(TicketHolderBand, {
            props: { ...props, serialLabel: 'SX32 · Nr. 0042' },
            global,
        });

        expect(wrapper.get('[data-test="ticket-serial"]').text()).toBe(
            'SX32 · Nr. 0042',
        );
        expect(wrapper.get('[role="img"]').classes()).toEqual(
            expect.arrayContaining(['relative', 'z-30']),
        );
    });

    it('prints nothing for a ticket without a number', () => {
        const wrapper = mount(TicketHolderBand, { props, global });

        expect(wrapper.find('[data-test="ticket-serial"]').exists()).toBe(
            false,
        );
    });
});
