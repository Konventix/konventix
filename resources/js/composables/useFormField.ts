import { nextTick } from 'vue';

/**
 * The one way a form field is tied to its error (#180, ADR-0055).
 *
 * A field gets three ids from its name — the control's `id`, the
 * `InputError`'s `errorId` and an optional hint's `hintId` — and the
 * `aria-invalid` / `aria-describedby` pair that links the control to both.
 * No page writes an error id by hand: a hand-written id is the one that
 * drifts from the `InputError` it names and points at nothing.
 *
 * Pure on purpose. It holds no Vue state, so it can be called in
 * `<script setup>`, in a template expression and inside a `v-for` — where a
 * per-item composable call in setup cannot reach — and vitest, which runs in
 * the `node` environment without a DOM, can prove its output (the same
 * reason `entryConditions.ts` is pure).
 *
 * Deterministic ids rather than `useId()`: the server-rendered markup and the
 * hydrated client must agree, and a readable `for="email"` is worth more to
 * whoever reads the HTML than `v-0-1`. A component that can appear twice on
 * one page, or next to a field of the same name, passes a `scope`.
 *
 * No `role="alert"` per field: several refused fields would each talk over
 * the others. The announcement is `focusFirstInvalid()` — moving focus to the
 * first refused control makes a screen reader read its label, its state and
 * the error it is described by (#180).
 */

export type FormFieldOptions = { scope?: string; hint?: boolean };

export type FormFieldControlAttrs = {
    'aria-invalid': 'true' | undefined;
    'aria-describedby': string | undefined;
};

export type FormFieldInputAttrs = FormFieldControlAttrs & { id: string };

export type FormField = {
    id: string;
    errorId: string;
    hintId: string;
    describedBy(error?: string | null): string | undefined;
    inputAttrs(error?: string | null): FormFieldInputAttrs;
    memberAttrs(error?: string | null): FormFieldControlAttrs;
};

/**
 * `[scope, name]` joined by `-`; every run of characters an id should not
 * carry (the `.` of `consents.01J9…`, the brackets of `socialLinks[steam]`)
 * becomes one `-`, and a trailing one is dropped. Case is kept — a ULID is
 * case-sensitive.
 */
function fieldId(name: string, scope?: string): string {
    return [scope, name]
        .filter((part): part is string => part !== undefined && part !== '')
        .join('-')
        .replace(/[^A-Za-z0-9_-]+/g, '-')
        .replace(/-+$/, '');
}

export function useFormField(
    name: string,
    options: FormFieldOptions = {},
): FormField {
    const id = fieldId(name, options.scope);
    const errorId = `${id}-error`;
    const hintId = `${id}-hint`;

    /**
     * The hint first, then the error: the hint explains the ask, the error
     * the refusal (the order `entryConditionDescribedBy` pins). Undefined
     * rather than `''` when there is neither — an empty `aria-describedby`
     * points at nothing.
     */
    const describedBy = (error?: string | null): string | undefined => {
        const ids = [
            options.hint ? hintId : null,
            error ? errorId : null,
        ].filter((part): part is string => part !== null);

        return ids.length > 0 ? ids.join(' ') : undefined;
    };

    /**
     * For each radio of a group: the same pair, no `id` — the group's
     * members carry their own. Buttons a refusal is about bind only
     * `describedBy()`; `aria-invalid` is not a button state.
     */
    const memberAttrs = (error?: string | null): FormFieldControlAttrs => ({
        'aria-invalid': error ? 'true' : undefined,
        'aria-describedby': describedBy(error),
    });

    /** For the one control of a field. */
    const inputAttrs = (error?: string | null): FormFieldInputAttrs => ({
        id,
        ...memberAttrs(error),
    });

    return { id, errorId, hintId, describedBy, inputAttrs, memberAttrs };
}

/**
 * After a failed submit, move focus to the first refused control (operator
 * default 2026-09-25). Inertia calls `onError` before Vue has re-rendered
 * the `aria-invalid` attributes the new errors produce, so this waits one
 * `nextTick()` before it looks. Returns whether it found one; on the server
 * (no `document`) it returns `false` at once.
 */
export async function focusFirstInvalid(
    root: Pick<ParentNode, 'querySelector'> | null = globalThis.document ??
        null,
): Promise<boolean> {
    if (root === null) {
        return false;
    }

    await nextTick();

    const invalid = root.querySelector<HTMLElement>('[aria-invalid="true"]');
    invalid?.focus();

    return invalid !== null;
}
