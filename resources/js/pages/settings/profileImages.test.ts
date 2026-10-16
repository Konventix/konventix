import { describe, expect, it } from 'vitest';

import communityProfile from '../../../../app-modules/community/resources/js/pages/community/Profile.vue?raw';
import page from './Profile.vue?raw';

describe('settings/Profile images section', () => {
    it('stacks avatar and banner instead of placing them in two columns', () => {
        const start = page.indexOf('ref="avatarBlock"');
        const bannerStart = page.indexOf('ref="bannerBlock"');

        expect(start).toBeGreaterThan(-1);
        expect(bannerStart).toBeGreaterThan(start);

        const wrapperStart = page.lastIndexOf('<div', start);
        const slice = page.slice(
            page.lastIndexOf('<div', wrapperStart - 1),
            page.indexOf('<DeleteUser'),
        );

        expect(slice).not.toMatch(/(?:sm|md|lg):grid-cols-2/);
        expect(slice).toContain('class="grid gap-6"');
    });

    it('keeps the public profile overlap', () => {
        expect(communityProfile).toContain('-mt-14');
    });
});
