/**
 * Loads the ALTCHA widget (#770) on demand, in the browser only.
 *
 * The widget is a web component: importing it touches `customElements` and
 * `window`, so it can neither be a top-level import (the SSR bundle would
 * fail) nor load for pages that never show a challenge. `AltchaChallenge.vue`
 * calls `loadAltcha()` from `onMounted`.
 *
 * `altcha/external` is the CSP-strict build: it carries no inline workers,
 * so the proof of work runs in the two prebuilt worker files Vite emits as
 * ordinary same-origin assets (`worker-src 'self'`, which the policy already
 * grants) and no `blob:` source is added. The styles come from the package's
 * own stylesheet. The server uses PBKDF2/SHA-256 only (`AltchaChallenges`),
 * so the Argon2 and scrypt workers are not registered and not shipped.
 */
import type {} from 'altcha/types/global';

let loading: Promise<void> | null = null;

export function loadAltcha(language: string): Promise<void> {
    loading ??= (async () => {
        await import('altcha/external');
        await import('altcha/altcha.css');

        const [{ default: Pbkdf2Worker }, { default: ShaWorker }] =
            await Promise.all([
                import('altcha/workers/pbkdf2?worker'),
                import('altcha/workers/sha?worker'),
            ]);

        globalThis.$altcha.algorithms.set(
            'PBKDF2/SHA-256',
            () => new Pbkdf2Worker(),
        );
        globalThis.$altcha.algorithms.set('SHA-256', () => new ShaWorker());
    })();

    return loading.then(async () => {
        if (language.toLowerCase().startsWith('de')) {
            await import('altcha/i18n/de');
        }
    });
}
