import { describe, expect, it, vi } from 'vitest';
import type { ModerationRow } from './moderationDecisions';
import { moderationRowActions } from './moderationRowActions';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replace?: Record<string, string>) =>
        Object.entries(replace ?? {}).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

function row(overrides: Partial<ModerationRow>): ModerationRow {
    return {
        kind: 'reports',
        commentId: null,
        subjectLabel: 'Profile of Ann',
        resettableFields: {},
        removable: false,
        removeLabel: null,
        ...overrides,
    } as ModerationRow;
}

describe('moderationRowActions', () => {
    it('offers approve and remove for a pending comment', () => {
        const actions = moderationRowActions(
            row({ kind: 'pending', commentId: 'c1' }),
            vi.fn(),
        );

        expect(actions.map((action) => action.label)).toEqual([
            'Approve comment',
            'Remove',
        ]);
        expect(actions[1].destructive).toBe(true);
    });

    it('offers hide, dismiss and remove for a reported comment', () => {
        const actions = moderationRowActions(row({ commentId: 'c1' }), vi.fn());

        expect(actions.map((action) => action.label)).toEqual([
            'Hide',
            'Dismiss',
            'Remove comment',
        ]);
    });

    it('opens the dialog for reset and for a subject with its own wording', () => {
        const open = vi.fn();
        const target = row({
            resettableFields: { tagline: 'Tagline' },
            removable: true,
            removeLabel: 'Block profile',
        });
        const actions = moderationRowActions(target, open);

        expect(actions.map((action) => action.label)).toEqual([
            'Dismiss',
            'Mark handled',
            'Reset fields…',
            'Block profile',
        ]);

        (actions[2] as { onSelect: () => void }).onSelect();
        (actions[3] as { onSelect: () => void }).onSelect();

        expect(open).toHaveBeenNthCalledWith(1, target, 'reset');
        expect(open).toHaveBeenNthCalledWith(2, target, 'block');
    });
});
