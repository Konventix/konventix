import { afterEach, describe, expect, it, vi } from 'vitest';
import { brandReverbKey, echoAppKey, reverbAuthOptions } from '@/lib/reverbKey';

/**
 * The DOM shape Inertia v3 actually renders (#340's root cause): the page
 * JSON lives in a sibling `<script data-page="app" type="application/json">`
 * tag, never as a `data-page` attribute on the root element itself. A stub
 * `document.querySelector` is enough — no jsdom needed for two properties.
 */
function stubPageScript(script: { textContent: string | null } | null): void {
    vi.stubGlobal('document', {
        querySelector: (selector: string) =>
            script !== null && selector.includes('data-page="app"')
                ? script
                : null,
    });
}

describe('brandReverbKey', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('reads the key from the page script Inertia v3 renders beside the root element', () => {
        stubPageScript({
            textContent: JSON.stringify({
                props: { reverb: { key: 'brand-key-1234567890' } },
            }),
        });

        expect(brandReverbKey()).toBe('brand-key-1234567890');
    });

    it('is undefined on a host with no brand (reverb.key is null)', () => {
        stubPageScript({
            textContent: JSON.stringify({ props: { reverb: { key: null } } }),
        });

        expect(brandReverbKey()).toBeUndefined();
    });

    it('is undefined when the page script is missing entirely', () => {
        stubPageScript(null);

        expect(brandReverbKey()).toBeUndefined();
    });

    it('is undefined when the script holds no text (defensive; never happens in practice)', () => {
        stubPageScript({ textContent: '' });

        expect(brandReverbKey()).toBeUndefined();
    });

    it('is undefined during SSR, where there is no document at all', () => {
        vi.stubGlobal('document', undefined);

        expect(brandReverbKey()).toBeUndefined();
    });
});

describe('reverbAuthOptions', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('points Echo at the console route the admin host shares (#374)', () => {
        stubPageScript({
            textContent: JSON.stringify({
                props: {
                    reverb: {
                        key: 'operator-key',
                        authEndpoint: '/admin/broadcasting/auth',
                        app: 'operator',
                    },
                },
            }),
        });

        expect(reverbAuthOptions()).toEqual({
            authEndpoint: '/admin/broadcasting/auth',
        });
    });

    it('adds nothing on a brand host, so Echo keeps its default endpoint', () => {
        stubPageScript({
            textContent: JSON.stringify({
                props: {
                    reverb: {
                        key: 'brand-key',
                        authEndpoint: null,
                        app: 'brand',
                    },
                },
            }),
        });

        // An `authEndpoint: undefined` key would overwrite Echo's default in its option spread.
        expect(reverbAuthOptions()).toEqual({});
        expect('authEndpoint' in reverbAuthOptions()).toBe(false);
    });

    it('adds nothing without a page script, or during SSR', () => {
        stubPageScript(null);
        expect(reverbAuthOptions()).toEqual({});

        vi.stubGlobal('document', undefined);
        expect(reverbAuthOptions()).toEqual({});
    });
});

describe('echoAppKey', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    function stubReverb(reverb: Record<string, unknown>): void {
        stubPageScript({ textContent: JSON.stringify({ props: { reverb } }) });
    }

    it('uses the page key on a brand host and on the console', () => {
        stubReverb({ key: 'brand-key', app: 'brand' });
        expect(echoAppKey('vite-key')).toBe('brand-key');

        stubReverb({ key: 'operator-key', app: 'operator' });
        expect(echoAppKey('vite-key')).toBe('operator-key');
    });

    it('falls back to the build-time key on a brand host without a page key', () => {
        stubReverb({ key: null, app: 'brand' });
        expect(echoAppKey('vite-key')).toBe('vite-key');

        stubPageScript(null);
        expect(echoAppKey('vite-key')).toBe('vite-key');
    });

    it('never falls back on the console: no operator key, no Echo key', () => {
        stubReverb({ key: null, app: 'operator' });

        expect(echoAppKey('vite-key')).toBeUndefined();
    });
});
