// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import UndeliverableEmailCard from './UndeliverableEmailCard.vue';

vi.mock('@/routes/admin/users', () => ({
    markUndeliverable: (id: string) => ({
        url: `/admin/users/${id}/undeliverable`,
    }),
    clearUndeliverable: (id: string) => ({
        url: `/admin/users/${id}/undeliverable`,
    }),
}));

/**
 * #529 / #562: clearing a bounce mark does not lift the Messaging
 * suppression, so the card points at the suppression list; an operator mark
 * has no suppression.
 */
const suppressionNote =
    'The address is still on the suppression list, so mail to it stays refused. Lift the suppression on the suppression list instead; that clears this mark too.';

function mountCard(reason: string | null) {
    return mount(UndeliverableEmailCard, {
        props: {
            userId: 'u1',
            undeliverableAt: '2026-10-19T10:00:00Z',
            undeliverableReason: reason,
            canManage: true,
        },
        global: {
            mocks: {
                $t: (key: string, params?: Record<string, string>) =>
                    key.replace(/:(\w+)/g, (_m, name) => params?.[name] ?? ''),
            },
        },
    });
}

describe('UndeliverableEmailCard', () => {
    it.each(['hard_bounce', 'soft_bounce_repeated'])(
        'points at the suppression list for a %s mark',
        (reason) => {
            expect(mountCard(reason).text()).toContain(suppressionNote);
        },
    );

    it('shows no suppression note for an operator mark', () => {
        expect(mountCard('operator').text()).not.toContain(suppressionNote);
    });
});
