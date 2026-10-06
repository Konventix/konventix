// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import PresenceList from './PresenceList.vue';

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

type Person = Konventix.Community.Data.ShoutboxPresenceData;

const ada: Person = {
    ref: 'a',
    displayName: 'Ada',
    status: 'online',
    checkedIn: true,
};
const bob: Person = {
    ref: 'b',
    displayName: 'Bob',
    status: 'away',
    checkedIn: false,
};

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

        expect(withHub.text()).toContain('Ada');
        expect(withHub.text()).toContain('Checked in');
        expect(withHub.text()).toContain('On the hub');
        expect(withHub.text()).toContain('Bob');

        const roomOnly = render([ada], []);

        expect(roomOnly.text()).not.toContain('On the hub');
    });
});
