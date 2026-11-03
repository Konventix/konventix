import { describe, expect, it } from 'vitest';
import type { InboxNotification } from './notificationInbox';
import {
    applyFeed,
    archive,
    archiveRead,
    badgeText,
    bellLabel,
    bumpRevision,
    emptyInbox,
    failFeed,
    INBOX_LIMIT,
    inboxSocketKey,
    inboxView,
    markAllRead,
    markRead,
    receive,
    retryFeed,
} from './notificationInbox';

function notification(
    id: string,
    readAt: string | null = null,
): InboxNotification {
    return {
        id,
        topicKey: null,
        title: `Notification ${id}`,
        body: '<p>body</p>',
        url: null,
        readAt,
        archivedAt: null,
        createdAt: '2026-09-18T10:00:00+00:00',
        notice: null,
    };
}

describe('notificationInbox', () => {
    it('is not loaded until a feed lands, and then is', () => {
        const state = emptyInbox('u1');

        expect(state.loaded).toBe(false);

        applyFeed(state, { unread: 2, notifications: [notification('a')] });

        expect(state.loaded).toBe(true);
        expect(state.unread).toBe(2);
        expect(state.notifications.map((entry) => entry.id)).toEqual(['a']);
    });

    it('turns a failed fetch into a terminal state rather than endless loading', () => {
        const state = emptyInbox('u1');

        expect(inboxView(state)).toBe('loading');

        failFeed(state);

        expect(state.failed).toBe(true);
        expect(state.loaded).toBe(false);
        expect(inboxView(state)).toBe('failed');

        // Retry: back to loading, and a feed that lands clears the failure.
        retryFeed(state);

        expect(state.failed).toBe(false);
        expect(inboxView(state)).toBe('loading');

        applyFeed(state, { unread: 0, notifications: [] });

        expect(state.loaded).toBe(true);
        expect(state.failed).toBe(false);
        expect(inboxView(state)).toBe('empty');
    });

    it('shows the list once loaded, and keeps it over a later failure', () => {
        const state = emptyInbox('u1');
        applyFeed(state, { unread: 1, notifications: [notification('a')] });

        expect(inboxView(state)).toBe('list');

        // A refresh that fails after a successful load must not hide what
        // the person can already see behind the error line.
        failFeed(state);

        expect(inboxView(state)).toBe('list');
    });

    it('starts over for another account without carrying the failure along', () => {
        const state = emptyInbox('u1');
        failFeed(state);

        expect(emptyInbox('u2').failed).toBe(false);
        expect(inboxView(emptyInbox('u2'))).toBe('loading');
    });

    it('puts a push at the top, counts it once, and keeps the list short', () => {
        const state = emptyInbox('u1');
        applyFeed(state, {
            unread: 0,
            notifications: Array.from({ length: INBOX_LIMIT }, (_, index) =>
                notification(`n${index}`, '2026-09-18T09:00:00+00:00'),
            ),
        });

        receive(state, notification('fresh'));

        expect(state.notifications[0]?.id).toBe('fresh');
        expect(state.notifications).toHaveLength(INBOX_LIMIT);
        expect(state.unread).toBe(1);

        // A reconnect replays the same event; the feed fetch can race the
        // first push. Neither may count twice.
        receive(state, notification('fresh'));

        expect(state.unread).toBe(1);
        expect(
            state.notifications.filter((entry) => entry.id === 'fresh'),
        ).toHaveLength(1);
    });

    it('marks one read exactly once and never counts below zero', () => {
        const state = emptyInbox('u1');
        applyFeed(state, {
            unread: 1,
            notifications: [
                notification('a'),
                notification('b', '2026-09-18T09:00:00+00:00'),
            ],
        });

        expect(markRead(state, 'a', '2026-09-18T10:05:00+00:00')).toBe(true);
        expect(state.notifications[0]?.readAt).toBe(
            '2026-09-18T10:05:00+00:00',
        );
        expect(state.unread).toBe(0);

        // Already read, unknown id: nothing to tell the server.
        expect(markRead(state, 'a')).toBe(false);
        expect(markRead(state, 'b')).toBe(false);
        expect(markRead(state, 'missing')).toBe(false);
        expect(state.unread).toBe(0);
    });

    it('marks everything read but leaves an earlier readAt alone', () => {
        const state = emptyInbox('u1');
        applyFeed(state, {
            unread: 7,
            notifications: [
                notification('a'),
                notification('b', '2026-09-18T09:00:00+00:00'),
            ],
        });

        markAllRead(state, '2026-09-18T10:05:00+00:00');

        expect(state.unread).toBe(0);
        expect(state.notifications.map((entry) => entry.readAt)).toEqual([
            '2026-09-18T10:05:00+00:00',
            '2026-09-18T09:00:00+00:00',
        ]);
    });

    it('names the count in the accessible label the way the cart link does', () => {
        expect(bellLabel(0)).toBe('Notifications');
        expect(bellLabel(1)).toBe('Notifications, 1 unread');
        expect(bellLabel(12)).toBe('Notifications, 12 unread');
    });

    it('caps the badge but not the label', () => {
        expect(badgeText(9)).toBe('9');
        expect(badgeText(10)).toBe('9+');
        expect(bellLabel(10)).toBe('Notifications, 10 unread');
    });
});

describe('inboxSocketKey', () => {
    it('subscribes with a brand app key', () => {
        expect(inboxSocketKey({ key: 'brand-key', app: 'brand' })).toBe(
            'brand-key',
        );
    });

    it('never subscribes with the operator console app, which has no user channel (#374)', () => {
        expect(
            inboxSocketKey({ key: 'operator-key', app: 'operator' }),
        ).toBeNull();
    });

    it('does not subscribe without a key', () => {
        expect(inboxSocketKey({ key: null, app: 'brand' })).toBeNull();
        expect(inboxSocketKey(undefined)).toBeNull();
    });
});

describe('archiving', () => {
    it('removes the entry and counts an unread one down, since archiving implies read', () => {
        const state = emptyInbox('u1');
        applyFeed(state, {
            unread: 1,
            notifications: [
                notification('a'),
                notification('b', '2026-09-18T09:00:00+00:00'),
            ],
        });

        expect(archive(state, 'a')).toBe(true);
        expect(state.notifications.map((entry) => entry.id)).toEqual(['b']);
        expect(state.unread).toBe(0);

        // A read entry leaves the count alone; an unknown one changes nothing.
        expect(archive(state, 'b')).toBe(true);
        expect(state.unread).toBe(0);
        expect(archive(state, 'missing')).toBe(false);
    });

    it('archives every read entry in the list and keeps the unread ones', () => {
        const state = emptyInbox('u1');
        applyFeed(state, {
            unread: 1,
            notifications: [
                notification('a'),
                notification('b', '2026-09-18T09:00:00+00:00'),
                notification('c', '2026-09-18T09:30:00+00:00'),
            ],
        });

        expect(archiveRead(state)).toEqual(['b', 'c']);
        expect(state.notifications.map((entry) => entry.id)).toEqual(['a']);
        expect(state.unread).toBe(1);
        expect(archiveRead(state)).toEqual([]);
    });

    it('counts a change from another tab so a page can refetch', () => {
        const state = emptyInbox('u1');

        expect(state.revision).toBe(0);

        bumpRevision(state);

        expect(state.revision).toBe(1);
    });
});
