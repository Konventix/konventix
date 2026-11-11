// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import AltchaChallenge from './AltchaChallenge.vue';

const finish = vi.hoisted(() => ({ handler: null as null | (() => void) }));

const page = vi.hoisted(() => ({
    props: { altchaRequired: true, errors: {} } as {
        altchaRequired: boolean;
        errors: Record<string, string>;
    },
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => page,
    router: {
        on: (_event: string, handler: () => void) => {
            finish.handler = handler;

            return () => {
                finish.handler = null;
            };
        },
    },
}));
vi.mock('@/lib/altcha', () => ({ loadAltcha: vi.fn(() => Promise.resolve()) }));
vi.mock('@/routes/captcha', () => ({
    challenge: (options: { query: { purpose: string } }) => ({
        url: `/captcha/challenge?purpose=${options.query.purpose}`,
    }),
}));
vi.mock('@/composables/useFormField', () => ({
    useFormField: () => ({ errorId: 'altcha-error' }),
}));

/**
 * A stand-in for the web component: the real one needs workers and
 * `crypto.subtle`, which is what the browser test covers. What is checked
 * here is the contract with the form.
 */
class FakeWidget extends HTMLElement {
    reset = vi.fn();
    verify = vi.fn(() => Promise.resolve(null));
}
customElements.define('altcha-widget', FakeWidget);

function mountChallenge() {
    return mount(AltchaChallenge, {
        props: { purpose: 'signup' },
        attachTo: document.body,
        global: { mocks: { $t: (key: string) => key } },
    });
}

function emitState(
    wrapper: ReturnType<typeof mountChallenge>,
    state: string,
    payload?: string,
) {
    wrapper
        .get('altcha-widget')
        .element.dispatchEvent(
            new CustomEvent('statechange', { detail: { state, payload } }),
        );
}

describe('AltchaChallenge', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
        finish.handler = null;
        page.props = { altchaRequired: true, errors: {} };
    });

    it('starts the widget by itself for the purpose it was given', async () => {
        const wrapper = mountChallenge();
        await flushPromises();

        const widget = wrapper.get('altcha-widget').element;

        expect(widget.getAttribute('challenge')).toBe(
            '/captcha/challenge?purpose=signup',
        );
        expect(widget.getAttribute('auto')).toBe('onload');
    });

    it('renders nothing, and loads nothing, until the server says a challenge is due', async () => {
        page.props = { altchaRequired: false, errors: {} };

        const wrapper = mountChallenge();
        await flushPromises();

        expect(wrapper.find('[data-test="altcha"]').exists()).toBe(false);
        expect(document.querySelector('altcha-widget')).toBeNull();
    });

    it('shows itself for a refusal even when the page did not know a challenge was due', async () => {
        page.props = {
            altchaRequired: false,
            errors: { altcha: 'Please wait.' },
        };

        const wrapper = mountChallenge();
        await flushPromises();

        expect(wrapper.find('altcha-widget').exists()).toBe(true);
        expect(wrapper.text()).toContain('Please wait.');
    });

    it('posts the payload in the hidden altcha field once verified', async () => {
        const wrapper = mountChallenge();
        await flushPromises();

        const input = wrapper.get('input[name="altcha"]');

        expect((input.element as HTMLInputElement).value).toBe('');

        emitState(wrapper, 'verifying');
        await flushPromises();
        expect(wrapper.get('[data-test="altcha-status"]').text()).toBe(
            'Running the security check…',
        );

        emitState(wrapper, 'verified', 'cGF5bG9hZA==');
        await flushPromises();
        expect((input.element as HTMLInputElement).value).toBe('cGF5bG9hZA==');
        expect(wrapper.get('[data-test="altcha-status"]').text()).toBe(
            'Security check complete.',
        );
    });

    it('holds a submit that comes before the solution and sends it when the check completes', async () => {
        const form = document.createElement('form');
        form.requestSubmit = vi.fn();
        document.body.appendChild(form);

        const wrapper = mount(AltchaChallenge, {
            props: { purpose: 'signup' },
            attachTo: form,
            global: { mocks: { $t: (key: string) => key } },
        });
        await flushPromises();

        const early = new Event('submit', { cancelable: true, bubbles: true });
        form.dispatchEvent(early);

        expect(early.defaultPrevented).toBe(true);
        expect(form.requestSubmit).not.toHaveBeenCalled();

        emitState(wrapper, 'verified', 'cGF5bG9hZA==');
        await flushPromises();

        expect(form.requestSubmit).toHaveBeenCalledOnce();

        // Solved: the next submit is not touched.
        const later = new Event('submit', { cancelable: true, bubbles: true });
        form.dispatchEvent(later);

        expect(later.defaultPrevented).toBe(false);
    });

    it('solves again after a visit finishes, because a solution is single use', async () => {
        const wrapper = mountChallenge();
        await flushPromises();
        emitState(wrapper, 'verified', 'cGF5bG9hZA==');
        await flushPromises();

        finish.handler?.();
        await flushPromises();

        const widget = wrapper.get('altcha-widget')
            .element as unknown as FakeWidget;

        expect(widget.reset).toHaveBeenCalledOnce();
        expect(widget.verify).toHaveBeenCalledOnce();
        expect(
            (wrapper.get('input[name="altcha"]').element as HTMLInputElement)
                .value,
        ).toBe('');
    });

    it('cleans up on unmount', async () => {
        const wrapper = mountChallenge();
        await flushPromises();

        wrapper.unmount();

        expect(document.querySelector('altcha-widget')).toBeNull();
        expect(finish.handler).toBeNull();
    });
});
