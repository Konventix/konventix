// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import RoomPanel from './RoomPanel.vue';

/**
 * Spec A6/S15-17 for the panel Community contributes to Competition's pages:
 * `id="chat"` anchor, an empty room that still renders its wall, a finished
 * match that says the chat is read-only instead of offering a composer, and
 * a failed load that says so.
 */
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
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

vi.mock(
    '@/actions/Konventix/Platform/Http/Controllers/Interactions/ReportController',
    () => ({ default: { subject: () => ({ url: '/report' }) } }),
);

vi.mock('@/components/interactions/ReportDialog.vue', () => ({
    default: { render: () => null },
}));

class FakeIntersectionObserver {
    observe(): void {}

    disconnect(): void {}
}

function snapshot(fields: Record<string, unknown> = {}) {
    return {
        roomId: 'room-1',
        channel: 'private-community.room.room-1',
        kind: 'match',
        lines: [],
        hasOlder: false,
        notice: null,
        mute: null,
        retryAfterSeconds: null,
        maxLength: 500,
        syncedAt: '2026-10-06T10:00:00+00:00',
        canWrite: true,
        canModerate: false,
        readOnlyReason: null,
        presence: [],
        viewerRole: 'side_a',
        lastReadMessageId: null,
        ...fields,
    };
}

const fetchMock = vi.fn<typeof fetch>();

function render(extra: { composerHint?: string | null } = {}) {
    return mount(RoomPanel, {
        props: {
            kind: 'match',
            subjectId: 'm-1',
            messagesUrl: '/live/rooms/match/m-1/messages',
            postUrl: '/live/rooms/match/m-1/messages',
            readUrl: '/live/rooms/match/m-1/read',
            presenceUrl: '/live/rooms/match/m-1/presence',
            sideNames: { '1': 'Team Rot', '2': 'Team Blau' },
            ...extra,
        },
        global: { mocks: { $t: (key: string) => key } },
        attachTo: document.body,
    });
}

describe('RoomPanel', () => {
    beforeEach(() => {
        vi.stubGlobal('IntersectionObserver', FakeIntersectionObserver);
        vi.stubGlobal('fetch', fetchMock);
        fetchMock.mockReset();
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('is the #chat anchor and renders the wall of an empty room with a composer', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: () => Promise.resolve(snapshot()),
        } as unknown as Response);

        const wrapper = render();
        expect(wrapper.find('section#chat').exists()).toBe(true);

        await flushPromises();

        expect(wrapper.text()).toContain(
            "It's quiet here so far. Write the first message.",
        );
        expect(wrapper.find('textarea').exists()).toBe(true);

        wrapper.unmount();
    });

    it('replaces the composer by the read-only sentence on a finished match', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: () =>
                Promise.resolve(
                    snapshot({
                        canWrite: false,
                        readOnlyReason: 'read_only',
                        notice: 'This chat is read-only.',
                    }),
                ),
        } as unknown as Response);

        const wrapper = render();
        await flushPromises();

        expect(wrapper.text()).toContain('This chat is read-only.');
        expect(wrapper.find('textarea').exists()).toBe(false);

        wrapper.unmount();
    });

    it('shows the composer hint under the composer while the viewer can write, and never without one', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: () => Promise.resolve(snapshot()),
        } as unknown as Response);

        const hinted = render({
            composerHint: 'Also shown in the game server',
        });
        await flushPromises();

        expect(hinted.text()).toContain('Also shown in the game server');
        hinted.unmount();

        const plain = render();
        await flushPromises();

        expect(plain.text()).not.toContain('Also shown in the game server');
        plain.unmount();
    });

    it('shows no composer hint where the viewer cannot write', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: () =>
                Promise.resolve(
                    snapshot({
                        canWrite: false,
                        readOnlyReason: 'read_only',
                        notice: 'This chat is read-only.',
                    }),
                ),
        } as unknown as Response);

        const wrapper = render({
            composerHint: 'Also shown in the game server',
        });
        await flushPromises();

        expect(wrapper.text()).not.toContain('Also shown in the game server');
        wrapper.unmount();
    });

    it('says so when the chat could not be loaded', async () => {
        fetchMock.mockResolvedValue({ ok: false } as unknown as Response);

        const wrapper = render();
        await flushPromises();

        expect(wrapper.text()).toContain('The chat could not be loaded.');

        wrapper.unmount();
    });

    it('closes the room when the heartbeat says the viewer may no longer read it', async () => {
        fetchMock.mockImplementation((input) =>
            Promise.resolve(
                String(input).endsWith('/presence')
                    ? ({
                          ok: false,
                          status: 404,
                          json: () => Promise.resolve({ leave: true }),
                      } as unknown as Response)
                    : ({
                          ok: true,
                          json: () => Promise.resolve(snapshot()),
                      } as unknown as Response),
            ),
        );

        const wrapper = render();
        await flushPromises();

        expect(wrapper.text()).toContain('You can no longer read this chat.');
        expect(wrapper.find('textarea').exists()).toBe(false);

        wrapper.unmount();
    });
});
