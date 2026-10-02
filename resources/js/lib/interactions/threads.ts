/**
 * Thread assembly for `CommentThread.vue` (ADR-0076, D-INT-03): roots in the
 * server's order, replies one level deep under their root. Pure so Vitest
 * can test it without a DOM (`.ai/rules/js.md`).
 */
type Comment = Konventix.Platform.Data.Interactions.CommentData;

export type Thread = { root: Comment; replies: Comment[] };

export function assembleThreads(comments: Comment[]): Thread[] {
    const threads: Thread[] = [];
    const byRoot = new Map<string, Thread>();

    for (const comment of comments) {
        if (comment.parentId === null) {
            const thread = { root: comment, replies: [] };
            byRoot.set(comment.id, thread);
            threads.push(thread);
        }
    }

    for (const comment of comments) {
        if (comment.parentId !== null) {
            byRoot.get(comment.parentId)?.replies.push(comment);
        }
    }

    return threads;
}

export function mergeThreads(
    existing: Thread[],
    incoming: Comment[],
): Thread[] {
    const known = new Set(existing.map((thread) => thread.root.id));

    return [
        ...existing,
        ...assembleThreads(incoming).filter(
            (thread) => !known.has(thread.root.id),
        ),
    ];
}

export function withComment(threads: Thread[], comment: Comment): Thread[] {
    if (comment.parentId === null) {
        return [...threads, { root: comment, replies: [] }];
    }

    return threads.map((thread) =>
        thread.root.id === comment.parentId
            ? { ...thread, replies: [...thread.replies, comment] }
            : thread,
    );
}

/** Mirrors `DeleteOwnComment`: a root with replies stays as a placeholder. */
export function withoutComment(threads: Thread[], id: string): Thread[] {
    return threads.flatMap((thread) => {
        if (thread.root.id === id) {
            return thread.replies.length > 0
                ? [
                      {
                          ...thread,
                          root: {
                              ...thread.root,
                              body: null,
                              state: 'removed' as const,
                              canDelete: false,
                              authorHandle: null,
                          },
                      },
                  ]
                : [];
        }

        const replies = thread.replies.filter((reply) => reply.id !== id);

        if (replies.length === 0 && thread.root.body === null) {
            return [];
        }

        return [{ ...thread, replies }];
    });
}

export function updateComment(
    threads: Thread[],
    id: string,
    patch: Partial<Comment>,
): Thread[] {
    return threads.map((thread) => ({
        root:
            thread.root.id === id ? { ...thread.root, ...patch } : thread.root,
        replies: thread.replies.map((reply) =>
            reply.id === id ? { ...reply, ...patch } : reply,
        ),
    }));
}
