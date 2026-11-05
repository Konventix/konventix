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
        // Read from `$attrs` in the template: `useAttrs()` is not reactive
        // inside a `computed`.
        expect(template).toMatch(
            /:aria-required="\(?\$attrs\['aria-required'\]/,
        );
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
    '/app-modules/commerce/resources/js/components/CartBillingFields.vue': 6,
    '/app-modules/commerce/resources/js/components/CartCoupons.vue': 1,
    '/app-modules/commerce/resources/js/pages/cart/Show.vue': 3,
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
    '/resources/js/pages/settings/Profile.vue': 18,
    '/resources/js/pages/settings/Security.vue': 3,
    '/app-modules/identity/resources/js/pages/settings/LinkedAccounts.vue': 1,
    '/resources/js/components/ProfileDisclosureFields.vue': 2,
    '/resources/js/components/DeleteUser.vue': 1,
    '/resources/js/components/PasskeyList.vue': 1,
    '/resources/js/components/TwoFactorAuthentication.vue': 1,
};

/**
 * The files whose `router`/`useForm` visits can come back with a refused
 * field, with the number of `onError: () => focusFirstInvalid(` they owe —
 * a visit has no `<Form>` tag the check below could see.
 */
/**
 * The `<Form>`s in `FIELD_WIRED_FILES` whose slot takes `errors`, counted by
 * hand: one each in registration/Register, auth/Register,
 * CompleteSocialSignup, Login, ForgotPassword, ResetPassword,
 * ConfirmPassword, TwoFactorChallenge, SetEmail, Profile, Security,
 * DeleteUser and TwoFactorAuthentication's confirm form = 13.
 */
const MATCHED_FORMS = 13;

const VISIT_FOCUS_FILES: Record<string, number> = {
    '/app-modules/commerce/resources/js/pages/cart/Show.vue': 1,
    '/app-modules/commerce/resources/js/components/CartCoupons.vue': 1,
    '/app-modules/commerce/resources/js/pages/cart/Confirm.vue': 1,
    '/app-modules/commerce/resources/js/pages/pay/Confirm.vue': 1,
    '/app-modules/commerce/resources/js/pages/pay/Order.vue': 1,
    '/app-modules/commerce/resources/js/pages/shop/Show.vue': 1,
    '/resources/js/pages/settings/Profile.vue': 2,
    '/resources/js/components/PasskeyList.vue': 1,
};

describe('form errors reach the field (#180)', () => {
    const files = Object.entries(FIELD_WIRED_FILES);

    /**
     * The purchase path in full (plan 2026-09-25): 74 tags in 28 files —
     * 51 in 18 pages plus 23 in 10 components (the profile's disclosure
     * consents moved into `ProfileDisclosureFields`, F2c; the invoice's
     * organization and VAT ID in `CartBillingFields`, #619).
     */
    it('covers the whole purchase path', () => {
        expect(files).toHaveLength(28);
        expect(files.reduce((sum, [, count]) => sum + count, 0)).toBe(74);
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

            expect(source, file).not.toMatch(/['"`][\w-]*[-_]error['"`]/);
        }
    });

    /**
     * `novalidate` lets the server's message reach the page instead of a
     * browser bubble that leaves nothing behind (#229); `@error` moves focus
     * to the first refused field once it has rendered. A form inside a
     * dialog passes its root, so the lookup stays inside the dialog
     * (`DeleteUser`); either way it is the shared helper, which waits for the
     * error to render before it moves focus.
     *
     * The number of matched forms is pinned: a slot that stops destructuring
     * `errors` would otherwise let a form drop out of the check unnoticed.
     *
     * Only Inertia's `<Form>` is matched. `PasskeyList`'s plain `<form>` is
     * outside this rule by design: it keeps a native `required` on the name,
     * because that check is what stops the WebAuthn ceremony from starting
     * without one; the server's error after the ceremony is wired like any
     * other.
     */
    it('turns native validation off on every form that shows errors', () => {
        let matched = 0;

        for (const [file] of files) {
            for (const form of openingTags(sources[file] ?? '', 'Form')) {
                if (/v-slot="\{[^}]*\berrors\b/.test(form)) {
                    matched++;
                    expect(attributeNames(form), file).toMatch(
                        /\snovalidate(?=[\s=/>])/,
                    );
                    expect(form, file).toMatch(/\s@error="focusFirstInvalid\(/);
                }
            }
        }

        expect(matched).toBe(MATCHED_FORMS);
    });

    it('moves focus after a failed router or useForm visit', () => {
        for (const [file, count] of Object.entries(VISIT_FOCUS_FILES)) {
            expect(sources[file], file).toBeDefined();
            expect(
                (sources[file] ?? '').split('onError: () => focusFirstInvalid(')
                    .length - 1,
                file,
            ).toBe(count);
        }
    });
});

/**
 * Staffing's console forms (#371): each file with the number of
 * `<InputError` tags its template holds, the same reminder the purchase path
 * has — a new error on a listed file changes the count and fails the first
 * test, the cue to wire it through `useFormField` and to focus it.
 */
const STAFFING_FILES: Record<string, number> = {
    '/app-modules/staffing/resources/js/components/roster/AssignDialog.vue': 1,
    '/app-modules/staffing/resources/js/components/roster/RoleFieldset.vue': 3,
    '/app-modules/staffing/resources/js/components/roster/ShiftEditorDialog.vue': 5,
    '/app-modules/staffing/resources/js/components/roster/ShiftPanel.vue': 1,
    '/app-modules/staffing/resources/js/components/teams/TeamEditorDialog.vue': 3,
    '/app-modules/staffing/resources/js/pages/admin/staffing/Teams.vue': 1,
};

/** The staffing files whose visits owe `onError` a focus on the refused field. */
const STAFFING_VISIT_FOCUS: Record<string, number> = {
    '/app-modules/staffing/resources/js/components/roster/AssignDialog.vue': 1,
    '/app-modules/staffing/resources/js/components/roster/ShiftEditorDialog.vue': 2,
    '/app-modules/staffing/resources/js/components/teams/TeamEditorDialog.vue': 1,
};

describe('staffing form errors reach the field (#371)', () => {
    const files = Object.entries(STAFFING_FILES);

    it('finds every listed file with its InputError count', () => {
        for (const [file, count] of files) {
            expect(sources[file], file).toBeDefined();
            expect(
                openingTags(sources[file] ?? '', 'InputError').length,
                file,
            ).toBe(count);
        }
    });

    it('binds every InputError id through useFormField and writes no id by hand', () => {
        for (const [file] of files) {
            expect(sources[file], file).toContain(
                "from '@/composables/useFormField'",
            );

            for (const tag of openingTags(sources[file] ?? '', 'InputError')) {
                expect(tag, file).toMatch(/\s:id="[^"]*errorId[^"]*"/);
                expect(tag, file).not.toMatch(/\sid="/);
            }
        }
    });

    it('turns native validation off on the two editor forms', () => {
        for (const file of [
            '/app-modules/staffing/resources/js/components/roster/ShiftEditorDialog.vue',
            '/app-modules/staffing/resources/js/components/teams/TeamEditorDialog.vue',
        ]) {
            const forms = openingTags(sources[file] ?? '', 'form');

            expect(forms, file).toHaveLength(1);
            expect(attributeNames(forms[0]), file).toMatch(
                /\snovalidate(?=[\s=/>])/,
            );
        }
    });

    it('moves focus after a failed visit', () => {
        for (const [file, count] of Object.entries(STAFFING_VISIT_FOCUS)) {
            expect(sources[file], file).toBeDefined();
            expect(
                (sources[file] ?? '').split('focusFirstInvalid(').length - 1,
                file,
            ).toBe(count);
        }
    });
});
