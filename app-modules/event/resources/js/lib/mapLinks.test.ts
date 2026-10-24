import { describe, expect, it } from 'vitest';
import { detectMapPlatform, mainMapLink, mapChoices } from './mapLinks';

const links: Konventix.Event.Data.MapLinksData = {
    openStreetMapUrl:
        'https://www.openstreetmap.org/?mlat=53.5&mlon=9.9#map=18/53.5/9.9',
    googleMapsUrl: 'https://www.google.com/maps/search/?api=1&query=53.5%2C9.9',
    appleMapsUrl: 'https://maps.apple.com/?ll=53.5,9.9&q=Hall',
    geoUri: 'geo:53.5,9.9?q=53.5,9.9(Hall)',
};

const android =
    'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Mobile Safari/537.36';
const iphone =
    'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';
const ipadAsMac =
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15';
const windows =
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';

describe('detectMapPlatform', () => {
    it('knows an Android phone by its user agent', () => {
        expect(detectMapPlatform({ userAgent: android })).toBe('android');
    });

    it('knows an Android browser that asked for the desktop site by its client hints', () => {
        expect(
            detectMapPlatform({
                userAgent: windows,
                userAgentData: { platform: 'Android' },
            }),
        ).toBe('android');
    });

    it('knows an iPhone and an iPad by their user agents', () => {
        expect(detectMapPlatform({ userAgent: iphone })).toBe('ios');
        expect(
            detectMapPlatform({
                userAgent: iphone.replace('iPhone', 'iPad'),
            }),
        ).toBe('ios');
    });

    it('knows an iPad that calls itself a Mac, and a Mac that does not touch', () => {
        expect(
            detectMapPlatform({
                userAgent: ipadAsMac,
                platform: 'MacIntel',
                maxTouchPoints: 5,
            }),
        ).toBe('ios');
        expect(
            detectMapPlatform({
                userAgent: ipadAsMac,
                platform: 'MacIntel',
                maxTouchPoints: 0,
            }),
        ).toBe('other');
    });

    it('takes a desktop and an empty answer for other', () => {
        expect(
            detectMapPlatform({ userAgent: windows, platform: 'Win32' }),
        ).toBe('other');
        expect(detectMapPlatform({})).toBe('other');
    });
});

describe('mainMapLink', () => {
    it('hands Android to the system app picker through the geo link, in the same tab', () => {
        expect(mainMapLink(links, 'android')).toEqual({
            href: links.geoUri,
            newTab: false,
        });
    });

    it('opens Apple Maps on iOS in the same tab', () => {
        expect(mainMapLink(links, 'ios')).toEqual({
            href: links.appleMapsUrl,
            newTab: false,
        });
    });

    it('opens OpenStreetMap in a new tab anywhere else', () => {
        expect(mainMapLink(links, 'other')).toEqual({
            href: links.openStreetMapUrl,
            newTab: true,
        });
    });
});

describe('mapChoices', () => {
    it('offers OpenStreetMap, Google Maps and Apple Maps, in that order', () => {
        expect(mapChoices(links)).toEqual([
            { key: 'openStreetMap', href: links.openStreetMapUrl },
            { key: 'googleMaps', href: links.googleMapsUrl },
            { key: 'appleMaps', href: links.appleMapsUrl },
        ]);
    });
});
