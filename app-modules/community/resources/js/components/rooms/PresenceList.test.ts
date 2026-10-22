// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import PresenceList from './PresenceList.vue';

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

type Person = Konventix.Community.Data.ShoutboxPresenceData;

const ada = {
    ref: 'a',
    username: 'ada',
    status: 'online',
    checkedIn: true,
} as Person;
const bob = {
    ref: 'b',
    username: 'bob',
    status: 'away',
    checkedIn: false,
} as Person;

function render(presence: Person[], hubVisitors: Person[]) {
    return mount(PresenceList, {
        props: { presence, hubVisitors },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('PresenceList', () => {
    it('says nobody is here when both groups are empty', () => {
        const wrapper = render([], []);

        expect(wrapper.text()).toContain("Who's here");
        expect(wrapper.text()).toContain('Nobody right now.');
        expect(wrapper.text()).not.toContain('On the hub');
    });

    it('lists the room, with the check-in badge, and the hub group only when it has people', () => {
        const withHub = render([ada], [bob]);

        expect(withHub.text()).toContain('@ada');
        expect(withHub.text()).toContain('Checked in');
        expect(withHub.text()).toContain('On the hub');
        expect(withHub.text()).toContain('@bob');

        const roomOnly = render([ada], []);

        expect(roomOnly.text()).not.toContain('On the hub');
    });

    // ADR-0065, D-CMM-09: the list prints handles; there is no real name in
    // a participant's rows, and nobody known is a neutral placeholder.
    it('prints a handle per row and a neutral placeholder for a person without one', () => {
        const wrapper = render(
            [ada, { ...ada, ref: 'x', username: null } as Person],
            [{ ...bob, ref: 'y', username: null } as Person],
        );

        expect(wrapper.text()).toContain('@ada');
        expect(wrapper.text().match(/Participant/g)).toHaveLength(2);
        expect(wrapper.text()).not.toContain('Unknown');
    });
});
