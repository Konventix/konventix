// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import TicketBadgeSettings from './TicketBadgeSettings.vue';

const put = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    router: { put: (...args: unknown[]) => put(...args) },
}));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@/routes/admission/tickets', () => ({
    badgeLabel: (id: string) => ({ url: `/my/tickets/${id}/badge-label.png` }),
}));
vi.mock('@/routes/admission/tickets/badge', () => ({
    update: (id: string) => ({ url: `/my/tickets/${id}/badge` }),
}));

const badge = {
    username: true,
    name: false,
    seat: true,
    ticketType: true,
    socialHandles: false,
    hasUsername: true,
    ticketTypeLocked: false,
    modes: {} as Record<string, string>,
    qrOwn: false,
    qr: true,
};

const stubs = {
    Checkbox: {
        props: ['modelValue', 'disabled', 'id'],
        emits: ['update:modelValue'],
        template:
            '<input type="checkbox" :id="id" :checked="modelValue" :disabled="disabled" @change="$emit(\'update:modelValue\', $event.target.checked)" />',
    },
};

function mountIt(overrides: Partial<typeof badge> = {}) {
    return mount(TicketBadgeSettings, {
        props: { admissionId: 'A1', badge: { ...badge, ...overrides } },
        global: { stubs, mocks: { $t: (key: string) => key } },
    });
}

describe('TicketBadgeSettings', () => {
    it('previews the printed label with the current switches', async () => {
        const wrapper = mountIt();

        expect(
            wrapper.get('[data-test="badge-preview"]').attributes('src'),
        ).toBe(
            '/my/tickets/A1/badge-label.png?username=1&name=0&seat=1&ticket_type=1&social_handles=0',
        );

        await wrapper.get('input[id="badge-name"]').setValue(true);

        expect(
            wrapper.get('[data-test="badge-preview"]').attributes('src'),
        ).toContain('name=1');
    });

    it('saves the switches', async () => {
        const wrapper = mountIt();
        await wrapper.get('input[id="badge-social_handles"]').setValue(true);
        await wrapper.get('[data-test="badge-save"]').trigger('click');

        expect(put).toHaveBeenCalledWith(
            '/my/tickets/A1/badge',
            {
                username: true,
                name: false,
                seat: true,
                ticket_type: true,
                social_handles: true,
            },
            expect.any(Object),
        );
    });

    it('points out the missing QR when there is no username', () => {
        const wrapper = mountIt({ hasUsername: false });

        expect(wrapper.find('[data-test="badge-no-username"]').exists()).toBe(
            true,
        );
        expect(wrapper.find('[data-test="badge-qr-note"]').exists()).toBe(
            false,
        );
    });

    it('says the QR is gone while the username switch is off', async () => {
        const wrapper = mountIt();
        expect(wrapper.find('[data-test="badge-qr-note"]').exists()).toBe(true);

        await wrapper.get('input[id="badge-username"]').setValue(false);

        expect(wrapper.find('[data-test="badge-qr-note"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-test="badge-qr-off-note"]').exists()).toBe(
            true,
        );
    });

    it('locks the ticket type for a crew ticket', () => {
        const wrapper = mountIt({ ticketTypeLocked: true });

        expect(
            wrapper.get('input[id="badge-ticket_type"]').attributes('disabled'),
        ).toBeDefined();
    });

    it('hides a field the organiser set to never and locks one set to always (#759)', () => {
        const wrapper = mountIt({
            modes: { seat: 'never', username: 'always' },
        });

        expect(wrapper.find('[data-test="badge-seat"]').exists()).toBe(false);
        expect(
            wrapper.get('[data-test="badge-username"]').attributes('disabled'),
        ).toBeDefined();
        expect(
            wrapper.get('[data-test="badge-name"]').attributes('disabled'),
        ).toBeUndefined();
    });

    it('offers the QR as a switch of its own only where the organiser made it a field (#759)', () => {
        expect(mountIt().find('[data-test="badge-qr"]').exists()).toBe(false);
        expect(
            mountIt({ qrOwn: true }).find('[data-test="badge-qr"]').exists(),
        ).toBe(true);
    });
});
