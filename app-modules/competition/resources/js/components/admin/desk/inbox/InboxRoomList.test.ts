// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { InboxRoom } from './inboxFilter';
import InboxRoomList from './InboxRoomList.vue';

/** Spec A7.2: a row says its unread count and its waiting state in text, not in an attribute a screen reader may skip. */
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));

vi.mock('@/lib/datetime', () => ({
    formatTime: () => '10:00',
    formatDateTime: (value: string) => value,
}));

function room(overrides: Partial<InboxRoom>): InboxRoom {
    return {
        kind: 'match',
        subjectId: 'm1',
        roomId: 'r1',
        bracket: null,
        round: 1,
        position: 1,
        state: 'live',
        sideNames: ['Alpha', 'Bravo'],
        lastLineAt: null,
        preview: 'We need an admin',
        unread: 3,
        lastAuthorRole: 'side_a',
        waitingForDesk: true,
        serverResult: null,
        ...overrides,
    };
}

function render(rooms: InboxRoom[]) {
    return mount(InboxRoomList, {
        props: { rooms, selected: null },
        global: {
            mocks: {
                $t: (key: string, replace: Record<string, string> = {}) =>
                    Object.entries(replace).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });
}

describe('InboxRoomList', () => {
    it('puts the unread count in text a screen reader reads, visible as the number', () => {
        const wrapper = render([room({})]);

        expect(wrapper.find('[aria-label]').exists()).toBe(false);
        expect(wrapper.get('.sr-only').text()).toBe('3 unread');
        expect(wrapper.text()).toContain('3');
    });

    it('shows no unread count for a read room', () => {
        const wrapper = render([room({ unread: 0 })]);

        expect(wrapper.text()).not.toContain('unread');
    });

    it('says a room waits for the desk, and tells the picked row', async () => {
        const wrapper = render([room({})]);

        expect(wrapper.text()).toContain('Waiting for the desk');

        await wrapper.get('button').trigger('click');
        expect(wrapper.emitted('select')?.[0]?.[0]).toMatchObject({
            subjectId: 'm1',
        });
    });
});
