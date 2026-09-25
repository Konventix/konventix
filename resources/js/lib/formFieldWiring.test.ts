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
