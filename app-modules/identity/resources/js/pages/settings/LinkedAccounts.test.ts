import { describe, expect, it } from 'vitest';
import page from './LinkedAccounts.vue?raw';

/**
 * #349: "Disconnect" answered 405. The page bound Wayfinder's plain route
 * call, `destroy(provider)`, which is `{ url, method }` — and Inertia's
 * `<Form>` reads `action`, not `url`. With no `action` the form submitted
 * its DELETE to the page's own URL, `/settings/linked-accounts`, which only
 * answers GET. The form variant, `destroy.form(provider)`, is
 * `{ action: '/settings/linked-accounts/steam?_method=DELETE', method:
 * 'post' }`.
 *
 * Read as source rather than mounted: `vitest.config.ts` is deliberately
 * standalone — no Vue plugin, no DOM, and no Wayfinder output, which is
 * generated and git-ignored and so absent from the `test:js` job. The
 * DELETE route itself is covered end to end in `LinkedAccountsTest.php`.
 */
describe('LinkedAccounts page', () => {
    it('binds the disconnect form to the route’s form variant', () => {
        expect(page).toContain('v-bind="destroy.form(account.provider)"');
        expect(page).not.toMatch(/v-bind="destroy\(/);
    });

    it('names the account by nickname, else SteamID64, and links its profile', () => {
        // Whitespace collapsed: prettier wraps the interpolation.
        expect(page.replace(/\s+/g, ' ')).toContain(
            "account.nickname ?? account.providerUserId ?? $t('Connected')",
        );
        expect(page).toContain(':href="account.profileUrl"');
        expect(page).toContain('rel="noopener noreferrer"');
    });
});
