import { describe, expect, it } from 'vitest';
import page from './Login.vue?raw';

/**
 * #533: the login page renders one sign-in button per provider the server
 * offers for log-in (`socialProviders`, already filtered) — no provider key
 * is written into the page. Read as source, like LinkedAccounts.test.ts: the
 * vitest config has no Wayfinder output and the props are pinned server-side
 * in SocialSignInPagesTest.php.
 */
describe('Login page social buttons', () => {
    it('renders the offered providers and hard-codes none', () => {
        expect(page).toContain('v-for="(provider, index) in socialProviders"');
        expect(page).toContain(
            "$t('Sign in with :provider', { provider: provider.label })",
        );
        expect(page).not.toMatch(/socialRedirect\(\s*'steam'/);
        expect(page).not.toContain("'Sign in with Steam'");
    });

    it('keeps the remember tick on every provider link', () => {
        expect(page).toContain(':href="socialRedirectUrl(provider.provider)"');
        expect(page).toContain('remember: remember.value ? 1 : 0');
    });

    it('hides the divider and button list when nothing is offered (#533)', () => {
        expect(page).toContain(
            'v-if="socialProviders.length > 0 || passkeySupported"',
        );
        expect(
            page.match(/socialProviders\.length > 0 \|\| passkeySupported/g),
        ).toHaveLength(2);
    });
});
