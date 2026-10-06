// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import RoomCompose from './RoomCompose.vue';
import RoomWall from './RoomWall.vue';
import type { WallEntry } from './wall';

/**
 * Spec A6/A7.1 and #324 for the wall component itself: the report button
 * only for a line somebody else wrote (never a game line without an account,
 * a system line or the viewer's own), one dedicated live region instead of
 * a live list, an empty room that renders, and a read marker that moves
 * only while the wall is on screen and the tab is visible.
 */
function interpolate(
    key: string,
    replace: Record<string, string> = {},
): string {
    return Object.entries(replace).reduce(
        (text, [name, value]) => text.replace(`:${name}`, value),
        key,
    );
}

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replace: Record<string, string> = {}) =>
        Object.entries(replace).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

vi.mock('@/lib/datetime', () => ({
    formatTime: () => '10:00',
    formatDateTime: (value: string) => value,
}));

vi.mock('vue-sonner', () => ({ toast: { error: vi.fn() } }));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: { reverb: { key: '' }, auth: { user: { id: 'u-1' } } },
    }),
}));

vi.mock('@laravel/echo-vue', () => ({ echo: vi.fn() }));

/** The one IntersectionObserver the wall opens on itself, driven by hand. */
const viewport = vi.hoisted(() => ({
    callbacks: [] as Array<
        (entries: Array<{ isIntersecting: boolean }>) => void
    >,
}));

class FakeIntersectionObserver {
    constructor(
        callback: (entries: Array<{ isIntersecting: boolean }>) => void,
    ) {
        viewport.callbacks.push(callback);
    }

    observe(): void {}

    disconnect(): void {}
}

function line(id: string, fields: Record<string, unknown> = {}): WallEntry {
    return {
        id,
        roomId: 'room-1',
        authorUserId: 'u-2',
        authorDisplayName: 'Bob',
        body: 'Hallo',
        postedAt: '2026-10-06T10:00:00+00:00',
        ...fields,
    } as unknown as WallEntry;
}

function wall(lines: WallEntry[]): Konventix.Community.Data.ShoutboxWallData {
    return {
        roomId: 'room-1',
        lines,
        hasOlder: false,
        notice: null,
        mute: null,
        retryAfterSeconds: null,
        maxLength: 500,
        syncedAt: '2026-10-06T10:00:00+00:00',
    };
}

const fetchMock = vi.fn<typeof fetch>();

function render(
    lines: WallEntry[],
    props: {
        reportable?: boolean;
        read?: string;
        composerHint?: string;
    } = {},
) {
    return mount(RoomWall, {
        props: {
            wall: wall(lines),
            endpoints: {
                messages: '/live/rooms/match/m-1/messages',
                post: '/live/rooms/match/m-1/messages',
                ...(props.read === undefined ? {} : { read: props.read }),
            },
            viewerId: 'u-1',
            sideNames: { '1': 'Team Rot', '2': 'Team Blau' },
            reportable: props.reportable ?? true,
            ...(props.composerHint === undefined
                ? {}
                : { composerHint: props.composerHint }),
        },
        global: { mocks: { $t: interpolate } },
        attachTo: document.body,
    });
}

function errorIdOf(wrapper: ReturnType<typeof mount>): string {
    return wrapper.get('p.text-danger').attributes('id') ?? '';
}

function readWrites(): string[] {
    return fetchMock.mock.calls
        .filter(([url]) => url === '/live/rooms/match/m-1/read')
        .map(
            ([, init]) =>
                (JSON.parse(String(init?.body ?? '{}')) as { message?: string })
                    .message ?? '',
        );
}

describe('RoomWall', () => {
    beforeEach(() => {
        viewport.callbacks = [];
        vi.stubGlobal('IntersectionObserver', FakeIntersectionObserver);
        vi.stubGlobal('fetch', fetchMock);
        fetchMock.mockReset();
        fetchMock.mockResolvedValue({
            ok: true,
            status: 204,
            json: () => Promise.resolve(null),
        } as unknown as Response);
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            value: 'visible',
        });
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('offers the report button only for a line somebody else wrote', async () => {
        const wrapper = render([
            line('01J00000000000000000000001'),
            line('01J00000000000000000000002', { authorUserId: 'u-1' }),
            line('01J00000000000000000000003', {
                authorUserId: null,
                authorDisplayName: null,
                source: 'game',
                authorLabel: 'player',
            }),
            line('01J00000000000000000000004', {
                authorUserId: null,
                authorDisplayName: null,
                body: null,
                source: 'system',
                systemKind: 'started',
                params: {},
            }),
        ]);

        const buttons = wrapper.findAll('button[aria-label="Report message"]');
        expect(buttons).toHaveLength(1);

        await buttons[0]!.trigger('click');
        expect(wrapper.emitted('report')?.[0]?.[0]).toMatchObject({
            id: '01J00000000000000000000001',
        });

        wrapper.unmount();
    });

    it('offers no report button where the caller does not take reports', () => {
        const wrapper = render([line('01J00000000000000000000001')], {
            reportable: false,
        });

        expect(
            wrapper.findAll('button[aria-label="Report message"]'),
        ).toHaveLength(0);

        wrapper.unmount();
    });

    it('announces from one dedicated live region, never from the list', () => {
        const wrapper = render([line('01J00000000000000000000001')]);

        expect(wrapper.findAll('[aria-live]')).toHaveLength(1);
        expect(wrapper.find('ul').attributes('aria-live')).toBeUndefined();
        expect(wrapper.find('[aria-live]').text()).toBe('');

        wrapper.unmount();
    });

    it('renders an empty room and lets the keyboard reach the scroll region', () => {
        const wrapper = render([]);

        expect(wrapper.text()).toContain(
            "It's quiet here so far. Write the first message.",
        );
        expect(
            wrapper
                .find('[tabindex="0"][aria-label="Message history"]')
                .exists(),
        ).toBe(true);

        wrapper.unmount();
    });

    it('ties the composer hint to the textarea, so a screen reader reads it with the field', () => {
        const wrapper = render([], {
            composerHint: 'Also shown in the game server',
        });
        const hint = wrapper
            .findAll('p')
            .find((p) => p.text() === 'Also shown in the game server');
        const describedBy = wrapper
            .get('textarea')
            .attributes('aria-describedby');

        expect(hint?.attributes('id')).toBeTruthy();
        expect(describedBy).toBe(hint?.attributes('id'));

        wrapper.unmount();
    });

    it('describes the textarea by nothing without a hint', () => {
        const wrapper = render([]);

        expect(wrapper.get('textarea').attributes('aria-describedby')).toBe(
            undefined,
        );

        wrapper.unmount();
    });

    it('joins the hint and the refusal in aria-describedby when both exist', () => {
        const wrapper = mount(RoomCompose, {
            props: {
                canWrite: true,
                notice: null,
                refusal: 'Slow down.',
                remaining: null,
                maxLength: 500,
                send: () => Promise.resolve(true),
                describedBy: 'hint-1',
            },
            global: { mocks: { $t: interpolate } },
        });
        const error = wrapper.get('p#' + CSS.escape(errorIdOf(wrapper)));
        const ids = (
            wrapper.get('textarea').attributes('aria-describedby') ?? ''
        ).split(' ');

        expect(ids).toEqual(['hint-1', error.attributes('id')]);

        wrapper.unmount();
    });

    it('marks the newest line read only once the wall is on screen in a visible tab', async () => {
        const wrapper = render(
            [
                line('01J00000000000000000000001'),
                line('01J00000000000000000000002'),
            ],
            { read: '/live/rooms/match/m-1/read' },
        );
        await flushPromises();

        // Mounted, but not on screen yet (a hidden tab panel, scrolled away).
        expect(readWrites()).toEqual([]);

        for (const callback of viewport.callbacks) {
            callback([{ isIntersecting: true }]);
        }

        await flushPromises();

        expect(readWrites()).toEqual(['01J00000000000000000000002']);

        wrapper.unmount();
    });

    it('marks nothing read while the tab is hidden, even on screen', async () => {
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            value: 'hidden',
        });

        const wrapper = render([line('01J00000000000000000000001')], {
            read: '/live/rooms/match/m-1/read',
        });

        for (const callback of viewport.callbacks) {
            callback([{ isIntersecting: true }]);
        }

        await flushPromises();

        expect(readWrites()).toEqual([]);

        wrapper.unmount();
    });
});
