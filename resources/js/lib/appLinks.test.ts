import { describe, expect, it } from 'vitest';
import { appLinkScheme, newAppLinks } from './appLinks';

describe('appLinkScheme', () => {
    it('names the app a link opens', () => {
        expect(appLinkScheme('ts3server://ts.sxlan.de')).toBe('ts3server');
        expect(appLinkScheme(' Discord://x ')).toBe('discord');
    });

    it('is null for page links and unknown schemes', () => {
        expect(appLinkScheme('https://sxlan.de')).toBeNull();
        expect(appLinkScheme('/policies/imprint')).toBeNull();
        expect(appLinkScheme('skype://x')).toBeNull();
        expect(appLinkScheme(null)).toBeNull();
    });
});

describe('newAppLinks', () => {
    it('lists only app links the saved list did not have', () => {
        expect(
            newAppLinks(
                ['ts3server://a', 'https://b', 'discord://c', 'discord://c'],
                ['ts3server://a'],
            ),
        ).toEqual(['discord://c']);
    });

    it('is empty when nothing new opens a program', () => {
        expect(newAppLinks(['ts3server://a', '/x'], ['ts3server://a'])).toEqual(
            [],
        );
    });
});
