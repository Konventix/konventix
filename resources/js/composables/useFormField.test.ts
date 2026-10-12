import { describe, expect, it } from 'vitest';
import { focusFirstInvalid, useFormField } from './useFormField';

/**
 * The one way a form field is wired to its error (#180, ADR-0055). The
 * expected ids are derived by hand from the rule in the composable's
 * docblock: scope and name joined by `-`, every run outside
 * `[A-Za-z0-9_-]` becomes one `-`, a trailing `-` is dropped, case kept.
 */
describe('useFormField — ids and attributes', () => {
    it('derives the id trio from the name', () => {
        const field = useFormField('email');

        expect(field.id).toBe('email');
        expect(field.errorId).toBe('email-error');
        expect(field.hintId).toBe('email-hint');
    });

    it('prefixes the scope and flattens dots and brackets', () => {
        expect(useFormField('code', { scope: 'two-factor' }).id).toBe(
            'two-factor-code',
        );
        // `.` is one run → `-`; the ULID keeps its case.
        expect(useFormField('consents.01J9ZQ').id).toBe('consents-01J9ZQ');
        // `[` → `-`, the trailing `]` → `-` is trimmed.
        expect(useFormField('socialLinks[steam]').id).toBe('socialLinks-steam');
        expect(useFormField('recovery_code').id).toBe('recovery_code');
    });

    it('describes nothing without a hint or an error', () => {
        const field = useFormField('email');

        expect(field.describedBy(undefined)).toBeUndefined();
        expect(field.describedBy(null)).toBeUndefined();
        expect(field.describedBy('')).toBeUndefined();
        expect(field.inputAttrs('')).toEqual({
            id: 'email',
            'aria-invalid': undefined,
            'aria-describedby': undefined,
        });
    });

    it('marks the control invalid and points at the error', () => {
        expect(useFormField('email').inputAttrs('Required.')).toEqual({
            id: 'email',
            'aria-invalid': 'true',
            'aria-describedby': 'email-error',
        });
    });

    it('keeps the hint first and adds the error after it', () => {
        const field = useFormField('username', { hint: true });

        expect(field.describedBy(undefined)).toBe('username-hint');
        expect(field.describedBy('Taken.')).toBe(
            'username-hint username-error',
        );
    });

    it('gives group members the aria pair without an id', () => {
        const attrs = useFormField('visibility').memberAttrs('x');

        expect(attrs).not.toHaveProperty('id');
        expect(attrs).toEqual({
            'aria-invalid': 'true',
            'aria-describedby': 'visibility-error',
        });
    });
});

describe('focusFirstInvalid', () => {
    it('focuses the first invalid element after the next render', async () => {
        const seen: string[] = [];
        let focused = 0;
        const root = {
            querySelector: (selector: string) => {
                seen.push(selector);

                return { focus: () => focused++ } as unknown as HTMLElement;
            },
        } as Pick<ParentNode, 'querySelector'>;

        await expect(focusFirstInvalid(root)).resolves.toBe(true);
        expect(seen).toEqual(['[aria-invalid="true"]']);
        expect(focused).toBe(1);
    });

    it('reports false when nothing is invalid', async () => {
        const root = {
            querySelector: () => null,
        } as Pick<ParentNode, 'querySelector'>;

        await expect(focusFirstInvalid(root)).resolves.toBe(false);
    });

    it('looks only inside the root it is given, so a stale invalid field of another form keeps its focus (#369)', async () => {
        const focused: string[] = [];
        const formRoot = (name: string, invalid: boolean) =>
            ({
                querySelector: () =>
                    invalid
                        ? ({
                              focus: () => focused.push(name),
                          } as unknown as HTMLElement)
                        : null,
            }) as Pick<ParentNode, 'querySelector'>;

        const avatar = formRoot('avatar', true);
        const banner = formRoot('banner', false);

        await expect(focusFirstInvalid(avatar)).resolves.toBe(true);
        await expect(focusFirstInvalid(banner)).resolves.toBe(false);

        expect(focused).toEqual(['avatar']);
    });

    it('does nothing without a document', async () => {
        await expect(focusFirstInvalid(null)).resolves.toBe(false);
    });
});
