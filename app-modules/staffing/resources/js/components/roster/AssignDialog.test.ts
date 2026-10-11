// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/routes/admin/events/staffing/members', () => ({
    search: (event: string) => ({ url: `/e/${event}/members` }),
}));
vi.mock('@/routes/admin/events/staffing/roles', () => ({
    assign: () => ({ url: '/assign' }),
}));
vi.mock('../../lib/rosterActions', () => ({
    actingShift: ref(null),
    rosterAction: vi.fn(),
}));

import AssignDialog from './AssignDialog.vue';

const passThrough = { template: '<div><slot /></div>' };

function mountDialog() {
    return mount(AssignDialog, {
        props: {
            open: true,
            eventId: 'e1',
            shiftId: 's1',
            role: { id: 'r1', name: 'Scanner' } as never,
        },
        global: {
            mocks: {
                $t: (k: string, r?: Record<string, string>) =>
                    k.replace(/:(\w+)/g, (_, n) => r?.[n] ?? ''),
            },
            stubs: {
                Dialog: passThrough,
                DialogContent: passThrough,
                DialogHeader: passThrough,
                DialogTitle: passThrough,
                DialogDescription: passThrough,
            },
        },
    });
}

const noMatch = 'No member matches this search.';

describe('AssignDialog search state (#371)', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    it('says searching, not "no match", while the debounce runs', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(() => new Promise(() => undefined)),
        );
        const wrapper = mountDialog();

        await wrapper.find('input').setValue('ad');

        expect(wrapper.text()).toContain('Searching…');
        expect(wrapper.text()).not.toContain(noMatch);
    });

    it('settles on "no match" once an answer without members arrives', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({ ok: true, json: async () => [] })),
        );
        const wrapper = mountDialog();

        await wrapper.find('input').setValue('ad');
        await vi.advanceTimersByTimeAsync(300);

        expect(wrapper.text()).not.toContain('Searching…');
        expect(wrapper.text()).toContain(noMatch);
    });

    it('stops saying searching when the request fails', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => {
                throw new TypeError('offline');
            }),
        );
        const wrapper = mountDialog();

        await wrapper.find('input').setValue('ad');
        await vi.advanceTimersByTimeAsync(300);

        expect(wrapper.text()).not.toContain('Searching…');
    });
});
