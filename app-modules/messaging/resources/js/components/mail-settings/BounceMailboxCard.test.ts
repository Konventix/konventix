// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import BounceMailboxCard from './BounceMailboxCard.vue';

vi.mock('@inertiajs/vue3', () => ({
    useHttp: () => reactive({ processing: false, post: vi.fn() }),
}));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

const translate = (key: string, replace: Record<string, string> = {}) =>
    Object.entries(replace).reduce(
        (line, [name, value]) => line.replace(`:${name}`, value),
        key,
    );

function mountCard(errors: Record<string, string> = {}) {
    return mount(BounceMailboxCard, {
        props: {
            mode: 'operator',
            hasPassword: false,
            fromAddress: null,
            testUrl: '/admin/mail-settings/operator/bounce-test',
            errors,
            allowUnencrypted: true,
            modelValue: {
                address: null,
                verp: null,
                imapHost: null,
                imapPort: null,
                imapEncryption: null,
                imapUsername: null,
                imapPassword: null,
                imapFolder: null,
            },
        },
        global: { mocks: { $t: translate } },
    });
}

/**
 * #562 §8.3 / ADR-0055: a refused field is tied to its message
 * (`useFormField`), the result of "Verbindung testen" lands in a live region
 * that is there before it speaks, and the encryption choices are words.
 */
describe('BounceMailboxCard', () => {
    it('ties each refused field to its error message', () => {
        const wrapper = mountCard({
            address: 'Enter a valid address.',
            imapHost: 'Required for the bounce mailbox.',
        });

        for (const [id, message] of [
            ['bounce-address', 'Enter a valid address.'],
            ['bounce-imap-host', 'Required for the bounce mailbox.'],
        ]) {
            const control = wrapper.get(`#${id}`);
            const describedBy = control.attributes('aria-describedby');

            expect(control.attributes('aria-invalid')).toBe('true');
            expect(describedBy).toBeTruthy();
            expect(wrapper.get(`#${describedBy}`).text()).toBe(message);
        }

        expect(
            wrapper.get('#bounce-imap-username').attributes('aria-invalid'),
        ).toBeUndefined();
    });

    it('renders the test result region before there is a result', () => {
        const region = mountCard().get('[data-test="bounce-mailbox-result"]');

        expect(region.attributes('role')).toBe('status');
        expect(region.attributes('aria-live')).toBe('polite');
        expect(region.text()).toBe('');
    });

    it('names the encryption choices in words, the default too', () => {
        const options = mountCard()
            .get('#bounce-imap-encryption')
            .findAll('option')
            .map((option) => option.text());

        expect(options).toEqual([
            'Default (SSL/TLS)',
            'SSL/TLS',
            'STARTTLS',
            'No encryption',
        ]);
    });
});
