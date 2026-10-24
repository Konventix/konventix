// @vitest-environment jsdom
import { renderToString } from '@vue/server-renderer';
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { createSSRApp, nextTick } from 'vue';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, values: Record<string, string> = {}) =>
        Object.entries(values).reduce(
            (text, [name, replacement]) =>
                text.replace(`:${name}`, replacement),
            key,
        ),
}));

import MapLinks from './MapLinks.vue';

const links: Konventix.Event.Data.MapLinksData = {
    openStreetMapUrl:
        'https://www.openstreetmap.org/?mlat=53.5&mlon=9.9#map=18/53.5/9.9',
    googleMapsUrl: 'https://www.google.com/maps/search/?api=1&query=53.5%2C9.9',
    appleMapsUrl: 'https://maps.apple.com/?ll=53.5,9.9&q=Lot%20A',
    geoUri: 'geo:53.5,9.9?q=53.5,9.9(Lot%20A)',
};

const android =
    'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/126.0.0.0 Mobile Safari/537.36';
const iphone =
    'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 Version/17.5 Mobile/15E148 Safari/604.1';

function withUserAgent(userAgent: string): void {
    vi.spyOn(window.navigator, 'userAgent', 'get').mockReturnValue(userAgent);
}

afterEach(() => {
    vi.restoreAllMocks();
});

describe('MapLinks', () => {
    it('server-renders OpenStreetMap as the main link, which is what a visitor without JavaScript gets', async () => {
        const html = await renderToString(
            createSSRApp(MapLinks, { links, placeName: 'Lot A' }),
        );

        expect(html).toContain(
            'href="https://www.openstreetmap.org/?mlat=53.5&amp;mlon=9.9#map=18/53.5/9.9"',
        );
        expect(html).not.toContain('geo:');
        expect(html).toContain('target="_blank"');
        expect(html).toContain('rel="noopener noreferrer"');
        // The menu is a closed details element: it opens without JavaScript.
        expect(html).toMatch(/<details(?![^>]*\sopen)/);
    });

    it('opens OpenStreetMap in a new tab on a desktop', async () => {
        withUserAgent(
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/126.0.0.0 Safari/537.36',
        );
        const wrapper = mount(MapLinks, { props: { links } });
        await nextTick();

        const main = wrapper.find('a');
        expect(main.attributes('href')).toBe(links.openStreetMapUrl);
        expect(main.attributes('target')).toBe('_blank');
        expect(main.attributes('rel')).toBe('noopener noreferrer');
        expect(main.text()).toContain('(opens in a new tab)');
    });

    it('hands an Android phone the geo link, in the same tab', async () => {
        withUserAgent(android);
        const wrapper = mount(MapLinks, { props: { links } });
        await nextTick();

        const main = wrapper.find('a');
        expect(main.attributes('href')).toBe(links.geoUri);
        expect(main.attributes('target')).toBeUndefined();
        expect(main.attributes('rel')).toBeUndefined();
        expect(main.text()).toContain('(opens your maps app)');
    });

    it('opens Apple Maps on an iPhone, in the same tab', async () => {
        withUserAgent(iphone);
        const wrapper = mount(MapLinks, { props: { links } });
        await nextTick();

        const main = wrapper.find('a');
        expect(main.attributes('href')).toBe(links.appleMapsUrl);
        expect(main.attributes('target')).toBeUndefined();
    });

    it('lists the same three choices on every device, each in a new tab', async () => {
        for (const userAgent of [
            android,
            iphone,
            'Mozilla/5.0 (X11; Linux x86_64) Firefox/127.0',
        ]) {
            withUserAgent(userAgent);
            const wrapper = mount(MapLinks, { props: { links } });
            await nextTick();

            const choices = wrapper.findAll('details li a');
            expect(choices.map((choice) => choice.attributes('href'))).toEqual([
                links.openStreetMapUrl,
                links.googleMapsUrl,
                links.appleMapsUrl,
            ]);
            expect(
                choices.map((choice) => choice.text().split(' (')[0]),
            ).toEqual(['OpenStreetMap', 'Google Maps', 'Apple Maps']);

            for (const choice of choices) {
                expect(choice.attributes('target')).toBe('_blank');
                expect(choice.attributes('rel')).toBe('noopener noreferrer');
            }
        }
    });

    it('names the place for a screen reader when it is one of several', async () => {
        const wrapper = mount(MapLinks, {
            props: { links, placeName: 'Lot A' },
        });
        await nextTick();

        expect(wrapper.find('a').text()).toContain(
            'for Lot A (opens in a new tab)',
        );
        expect(wrapper.find('summary').text()).toContain('Open with …');
        expect(wrapper.find('summary').text()).toContain('for Lot A');
    });

    it('asks nothing of a map provider: it draws only anchors, no frame, image or script', async () => {
        const wrapper = mount(MapLinks, { props: { links } });
        await nextTick();

        expect(
            wrapper.findAll('iframe, img, script, link, source'),
        ).toHaveLength(0);
        expect(wrapper.findAll('[src], [srcset], [data-src]')).toHaveLength(0);
    });
});
