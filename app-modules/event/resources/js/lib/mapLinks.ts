/**
 * The choice behind "Open in maps" (D-EVT-18). The server builds every URL
 * (`Data\MapLinksData`); this file only decides which one is the main link for
 * the device in the visitor's hand and lists the ones the "Open with …" menu
 * offers. Pure, so the choice is tested without a browser.
 */
type MapLinks = Konventix.Event.Data.MapLinksData;

/** The device the main link is chosen for. `other` is a desktop, and the answer without JavaScript. */
export type MapPlatform = 'android' | 'ios' | 'other';

/** What `detectMapPlatform()` reads of `navigator` — a stand-in is enough in a test. */
export type NavigatorHints = {
    userAgent?: string;
    platform?: string;
    maxTouchPoints?: number;
    userAgentData?: { platform?: string };
};

export type MapLink = {
    href: string;
    /** A web page opens in a new tab; a hand-over to the maps app leaves this one alone. */
    newTab: boolean;
};

export type MapChoice = {
    key: 'openStreetMap' | 'googleMaps' | 'appleMaps';
    href: string;
};

export function detectMapPlatform(hints: NavigatorHints): MapPlatform {
    const userAgent = hints.userAgent ?? '';

    // Chromium's client hints keep saying Android when the browser asks for
    // the desktop site and the user agent string stops saying it.
    if (
        /android/i.test(userAgent) ||
        hints.userAgentData?.platform === 'Android'
    ) {
        return 'android';
    }

    if (/iphone|ipad|ipod/i.test(userAgent)) {
        return 'ios';
    }

    // iPadOS 13 and later sends a Mac's user agent. A Mac has no touch screen.
    if (hints.platform === 'MacIntel' && (hints.maxTouchPoints ?? 0) > 1) {
        return 'ios';
    }

    return 'other';
}

/**
 * Android hands a `geo:` link to the system's app picker with the place name
 * as the label, iOS opens Apple Maps, anything else gets OpenStreetMap in a
 * new tab.
 */
export function mainMapLink(links: MapLinks, platform: MapPlatform): MapLink {
    switch (platform) {
        case 'android':
            return { href: links.geoUri, newTab: false };
        case 'ios':
            return { href: links.appleMapsUrl, newTab: false };
        default:
            return { href: links.openStreetMapUrl, newTab: true };
    }
}

/** The "Open with …" menu: the same three on every device. */
export function mapChoices(links: MapLinks): MapChoice[] {
    return [
        { key: 'openStreetMap', href: links.openStreetMapUrl },
        { key: 'googleMaps', href: links.googleMapsUrl },
        { key: 'appleMaps', href: links.appleMapsUrl },
    ];
}
