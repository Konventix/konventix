import { describe, expect, it } from 'vitest';

/**
 * The accessibility wiring the purchase path owes (ADR-0055, #180, #361),
 * pinned at the source. There is no mount harness (node environment, no
 * DOM), and a missing `aria-*` attribute is invisible at runtime: nothing
 * throws and nothing warns. So every component's source is read as text
 * through `import.meta.glob`, the way `inertiaFormOptions.test.ts` does.
 */
const sources = {
    ...import.meta.glob<string>('/resources/js/**/*.vue', {
        query: '?raw',
        import: 'default',
        eager: true,
    }),
    ...import.meta.glob<string>('/app-modules/*/resources/js/**/*.vue', {
        query: '?raw',
        import: 'default',
        eager: true,
    }),
};

/**
 * A component's template: the text from the first line-start `<template`.
 * The top-level block starts a line; a nested `<template #slot>` or a
 * docblock's mention of one is indented, so the script block is skipped.
 */
function templateOf(component: string): string {
    const templateStart = component.search(/^<template/m);

    return templateStart === -1 ? '' : component.slice(templateStart);
}

/**
 * The opening tag of every `<tagName>` in a component's template, up to the
 * first `>` outside a quoted attribute value — an attribute may hold an
 * arrow function, whose `=>` must not end the tag.
 */
function openingTags(component: string, tagName: string): string[] {
    const source = templateOf(component);
    const tags: string[] = [];
    const start = new RegExp(`<${tagName}(?=[\\s>/])`, 'g');
    let match: RegExpExecArray | null;

    while ((match = start.exec(source)) !== null) {
        let quote: string | null = null;
        let end = match.index;

        for (; end < source.length; end++) {
            const char = source[end];

            if (quote !== null) {
                quote = char === quote ? null : quote;
            } else if (char === '"' || char === "'") {
                quote = char;
            } else if (char === '>') {
                break;
            }
        }

        tags.push(source.slice(match.index, end + 1));
    }

    return tags;
}

/**
 * The attribute names of an opening tag, with every quoted value emptied —
 * a `required` inside a bound expression is not a `required` attribute.
 */
function attributeNames(tag: string): string {
    return tag.replace(/"[^"]*"|'[^']*'/g, '""');
}

describe('consent checkboxes (#361)', () => {
    /**
     * `aria-required` tells assistive technology the box is owed; a native
     * `required` would put one on reka-ui's hidden input too, and the
     * browser would then block the submit with its own bubble instead of
     * the server's message.
     */
    it('marks every consent box aria-required and never natively required', () => {
        const files = [
            '/resources/js/pages/auth/Register.vue',
            '/app-modules/identity/resources/js/pages/auth/CompleteSocialSignup.vue',
            '/app-modules/compliance/resources/js/pages/policies/Required.vue',
            '/app-modules/compliance/resources/js/components/CheckoutConsent.vue',
            '/app-modules/compliance/resources/js/components/RegistrationConsent.vue',
        ];

        for (const file of files) {
            expect(sources[file], file).toBeDefined();

            const boxes = openingTags(sources[file] ?? '', 'Checkbox');

            expect(boxes.length, file).toBeGreaterThan(0);

            for (const box of boxes) {
                expect(box, file).toContain('aria-required="true"');
                expect(attributeNames(box), file).not.toMatch(
                    /\srequired(?=[\s=/>])/,
                );
            }
        }
    });

    /**
     * reka-ui's `CheckboxRoot` writes `aria-required` from its own
     * `required` prop over any attribute; rendered as-child, the child
     * button's own binding wins the merge.
     */
    it('lets the checkbox button carry its own aria-required', () => {
        const checkbox =
            sources['/resources/js/components/ui/checkbox/Checkbox.vue'];

        expect(checkbox).toBeDefined();

        const template = templateOf(checkbox ?? '');

        expect(template).toContain('as-child');
        expect(template).toContain(':aria-required="ariaRequired"');
    });
});

/**
 * The purchase path's forms (#180 "Kaufpfad zuerst"): each file with the
 * number of `<InputError` tags its template holds. A new error on a listed
 * page changes the count and fails the first test below — the reminder to
 * wire it through `useFormField` as well.
 */
const FIELD_WIRED_FILES: Record<string, number> = {
    '/app-modules/registration/resources/js/pages/registration/Register.vue': 1,
    '/app-modules/registration/resources/js/components/RegistrationBillingFields.vue': 8,
    '/app-modules/registration/resources/js/components/EntryConditionCheckbox.vue': 1,
    '/app-modules/compliance/resources/js/components/CheckoutConsent.vue': 1,
    '/app-modules/compliance/resources/js/components/RegistrationConsent.vue': 1,
    '/app-modules/commerce/resources/js/components/CartBillingFields.vue': 4,
    '/app-modules/commerce/resources/js/pages/cart/Show.vue': 2,
    '/app-modules/commerce/resources/js/pages/cart/Confirm.vue': 1,
    '/app-modules/commerce/resources/js/pages/pay/Show.vue': 1,
    '/app-modules/commerce/resources/js/pages/pay/Order.vue': 1,
    '/app-modules/commerce/resources/js/pages/pay/Confirm.vue': 1,
    '/app-modules/commerce/resources/js/pages/shop/Show.vue': 1,
    '/resources/js/pages/auth/Register.vue': 6,
    '/app-modules/identity/resources/js/pages/auth/CompleteSocialSignup.vue': 4,
    '/resources/js/pages/auth/Login.vue': 2,
    '/resources/js/pages/auth/ForgotPassword.vue': 1,
    '/resources/js/pages/auth/ResetPassword.vue': 3,
    '/resources/js/pages/auth/ConfirmPassword.vue': 1,
    '/resources/js/pages/auth/TwoFactorChallenge.vue': 2,
    '/app-modules/identity/resources/js/pages/auth/SetEmail.vue': 1,
    '/resources/js/pages/settings/Profile.vue': 19,
    '/resources/js/pages/settings/Security.vue': 3,
    '/app-modules/identity/resources/js/pages/settings/LinkedAccounts.vue': 1,
    '/resources/js/components/DeleteUser.vue': 1,
    '/resources/js/components/PasskeyList.vue': 1,
    '/resources/js/components/TwoFactorAuthentication.vue': 1,
};

/**
 * Forms whose dialog moves focus itself instead of calling
 * `focusFirstInvalid()`: the delete-account dialog traps focus and its one
 * field is the first invalid one, while a document-wide lookup could pick a
 * field of the page behind the dialog. Such a form still owes an `@error`
 * handler; only which one is left to it.
 */
const DIALOG_FOCUS_FILES = new Set(['/resources/js/components/DeleteUser.vue']);

describe('form errors reach the field (#180)', () => {
    const files = Object.entries(FIELD_WIRED_FILES);

    /**
     * The purchase path in full (plan 2026-09-25): 69 tags in 26 files —
     * 51 in 18 pages plus 18 in 8 components.
     */
    it('covers the whole purchase path', () => {
        expect(files).toHaveLength(26);
        expect(files.reduce((sum, [, count]) => sum + count, 0)).toBe(69);
    });

    it('finds every listed file with its InputError count', () => {
        for (const [file, count] of files) {
            expect(sources[file], file).toBeDefined();
            expect(
                openingTags(sources[file] ?? '', 'InputError').length,
                file,
            ).toBe(count);
        }
    });

    it('binds every InputError id through useFormField', () => {
        for (const [file] of files) {
            for (const tag of openingTags(sources[file] ?? '', 'InputError')) {
                expect(tag, file).toMatch(/\s:id="[^"]*errorId[^"]*"/);
                expect(tag, file).not.toMatch(/\sid="/);
            }
        }
    });

    it('imports useFormField from the composable', () => {
        for (const [file] of files) {
            expect(sources[file], file).toContain(
                "from '@/composables/useFormField'",
            );
        }
    });

    /**
     * A `data-test` hook is a selector, not an id an `aria-describedby` could
     * name (Login's `passkey-login-error` box), so its value is left out.
     */
    it('leaves no hand-written error id', () => {
        for (const [file] of files) {
            const source = (sources[file] ?? '').replace(
                /\sdata-test="[^"]*"/g,
                '',
            );

            expect(source, file).not.toMatch(/['"`][\w-]*-error['"`]/);
        }
    });

    /**
     * `novalidate` lets the server's message reach the page instead of a
     * browser bubble that leaves nothing behind (#229); `@error` moves focus
     * to the first refused field once it has rendered — or, in a dialog
     * listed in `DIALOG_FOCUS_FILES`, to the dialog's own field.
     *
     * Only Inertia's `<Form>` is matched. `PasskeyList`'s plain `<form>` is
     * outside this rule by design: it keeps a native `required` on the name,
     * because that check is what stops the WebAuthn ceremony from starting
     * without one; the server's error after the ceremony is wired like any
     * other.
     */
    it('turns native validation off on every form that shows errors', () => {
        for (const [file] of files) {
            for (const form of openingTags(sources[file] ?? '', 'Form')) {
                if (/v-slot="\{[^}]*\berrors\b/.test(form)) {
                    expect(attributeNames(form), file).toMatch(
                        /\snovalidate(?=[\s=/>])/,
                    );

                    if (DIALOG_FOCUS_FILES.has(file)) {
                        expect(form, file).toMatch(/\s@error="[^"]+"/);
                    } else {
                        expect(form, file).toContain(
                            '@error="focusFirstInvalid()"',
                        );
                    }
                }
            }
        }
    });
});
