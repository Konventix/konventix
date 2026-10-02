import { describe, expect, it } from 'vitest';
import type { Thread } from './threads';
import {
    assembleThreads,
    mergeThreads,
    withComment,
    withoutComment,
} from './threads';

type Comment = Konventix.Platform.Data.Interactions.CommentData;

function comment(
    id: string,
    parentId: string | null = null,
    extra: Partial<Comment> = {},
): Comment {
    return {
        id,
        parentId,
        body: `Body ${id}`,
        state: 'visible',
        authorHandle: 'someone',
        authorProfileUrl: null,
        authorDeleted: false,
        postedAt: '2026-10-02T10:00:00+00:00',
        isMine: false,
        canDelete: false,
        reactionCount: 0,
        hasReacted: false,
        ...extra,
    };
}

describe('assembleThreads', () => {
    it('keeps the server order of roots and attaches replies in order', () => {
        const threads = assembleThreads([
            comment('a'),
            comment('a1', 'a'),
            comment('b'),
            comment('a2', 'a'),
        ]);

        expect(threads.map((thread) => thread.root.id)).toEqual(['a', 'b']);
        expect(threads[0].replies.map((reply) => reply.id)).toEqual([
            'a1',
            'a2',
        ]);
    });

    it('drops a reply whose root is not in the list', () => {
        expect(assembleThreads([comment('x1', 'x')])).toEqual([]);
    });
});

describe('mergeThreads', () => {
    it('appends a further page without duplicating a thread', () => {
        const first = assembleThreads([comment('a'), comment('b')]);

        expect(
            mergeThreads(first, [comment('b'), comment('c')]).map(
                (thread) => thread.root.id,
            ),
        ).toEqual(['a', 'b', 'c']);
    });
});

describe('withComment / withoutComment', () => {
    it('adds a root at the end and a reply under its root', () => {
        let threads: Thread[] = assembleThreads([comment('a')]);
        threads = withComment(threads, comment('b'));
        threads = withComment(threads, comment('a1', 'a'));

        expect(threads.map((thread) => thread.root.id)).toEqual(['a', 'b']);
        expect(threads[0].replies.map((reply) => reply.id)).toEqual(['a1']);
    });

    it('turns a deleted root with replies into a placeholder and drops a lonely one', () => {
        const threads = assembleThreads([
            comment('a'),
            comment('a1', 'a'),
            comment('b'),
        ]);
        const after = withoutComment(withoutComment(threads, 'a'), 'b');

        expect(after).toHaveLength(1);
        expect(after[0].root).toMatchObject({
            id: 'a',
            body: null,
            state: 'removed',
        });
        expect(withoutComment(after, 'a1')).toEqual([]);
    });
});
