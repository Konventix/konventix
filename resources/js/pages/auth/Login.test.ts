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
        expect(page).toMatch(
            /\$t\('Sign in with :provider', \{\s*provider: provider\.label,?\s*\}\)/,
        );
        expect(page).not.toMatch(/socialRedirect\(\s*'steam'/);
        expect(page).not.toContain("'Sign in with Steam'");
    });

    it('keeps the remember tick on every provider link', () => {
        expect(page).toContain(':href="socialRedirectUrl(provider.provider)"');
        expect(page).toContain('remember: remember.value ? 1 : 0');
    });

    it('hides the divider and button list when nothing is offered (#533)', () => {
        // The divider and the button list share one condition: a provider
        // button or the passkey button is actually visible.
        expect(page).toContain(
            'const alternativesVisible = computed(\n    () => providersVisible.value || passkeySupported.value,\n);',
        );
        expect(page.match(/v-if="alternativesVisible"/g)).toHaveLength(2);
    });

    it('hides the provider buttons, and the divider with them, under SSO only (#534)', () => {
        expect(page).toContain(
            '() => props.socialProviders.length > 0 && !props.consoleSso?.ssoOnly',
        );
        expect(page).toContain('<template v-if="!consoleSso?.ssoOnly">');
    });
});
