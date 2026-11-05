// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

/**
 * #672: no lifecycle button posts by itself. It opens a dialog; cancelling
 * sends nothing, confirming sends exactly one transition, the three final
 * ones also need the event's name typed, and Enter on the default focus
 * confirms nothing. The real `AlertDialog` is used (it portals to the body),
 * only Inertia's router and links are replaced.
 */
const post = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        setup:
            (_props, { slots }) =>
            () =>
                h('a', slots.default?.()),
    }),
    router: { post: (...args: unknown[]) => post(...args) },
}));

// The desk links are not under test; each route module answers a URL.
for (const [path, name] of [
    ['agenda', 'edit'],
    ['attendees', 'index'],
    ['entrance', 'index'],
    ['hub', 'edit'],
    ['pos', 'index'],
    ['shoutbox', 'show'],
    ['sponsors', 'edit'],
    ['staffing', 'index'],
]) {
    vi.doMock(`@/routes/admin/events/${path}`, () => ({
        [name]: (id: string) => ({ url: `/${path}/${id}` }),
    }));
}

const { default: Dashboard } = await import('./Dashboard.vue');

const mocks = {
    $t: (key: string, replacements: Record<string, string> = {}) =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
};

function event(startsAt: string) {
    return {
        id: 'ev1',
        name: 'SX31',
        state: 'published',
        startsAt,
        endsAt: '2099-11-22T13:00:00+01:00',
        timezone: 'Europe/Berlin',
    };
}

let wrapper: VueWrapper | undefined;

function open(transitions: string[], startsAt = '2099-11-20T18:00:00+01:00') {
    wrapper = mount(Dashboard, {
        attachTo: document.body,
        props: {
            event: event(startsAt),
            transitions,
            modules: {},
            can: {
                attendees: false,
                entrance: false,
                pos: false,
                sponsors: false,
            },
            slots: [],
        },
        global: { mocks },
    });
}

const dialog = () =>
    document.body.querySelector('[data-test="transition-dialog"]');
const confirmButton = () =>
    document.body.querySelector<HTMLButtonElement>(
        '[data-test="transition-confirm"]',
    );
const cancelButton = () =>
    Array.from(
        document.body.querySelectorAll<HTMLButtonElement>(
            '[role="alertdialog"] button',
        ),
    ).find((button) => button.textContent?.trim() === 'Cancel');

async function press(label: string): Promise<void> {
    const button = wrapper!
        .findAll('button')
        .find((candidate) => candidate.text() === label);

    expect(button, `button ${label}`).toBeDefined();
    await button!.trigger('click');
    await flushPromises();
}

async function type(id: string, value: string): Promise<void> {
    const input = document.body.querySelector<HTMLInputElement>(`#${id}`)!;

    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    await flushPromises();
}

beforeEach(() => {
    post.mockClear();
});

afterEach(() => {
    wrapper?.unmount();
    document.body.innerHTML = '';
});

describe('the lifecycle buttons on the event dashboard', () => {
    it('post nothing when pressed: they open the dialog', async () => {
        open(['start', 'cancel']);
        await press('Start');

        expect(dialog()).not.toBeNull();
        expect(post).not.toHaveBeenCalled();
    });

    it('send nothing when the dialog is cancelled', async () => {
        open(['publish']);
        await press('Publish');
        cancelButton()!.click();
        await flushPromises();

        expect(post).not.toHaveBeenCalled();
        expect(dialog()).toBeNull();
    });

    it('send exactly one transition when confirmed, however often confirm is pressed', async () => {
        open(['publish']);
        await press('Publish');
        confirmButton()!.click();
        confirmButton()?.click();
        await flushPromises();

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/admin/events/ev1/publish');
        expect(post.mock.calls[0][1]).toEqual({});
    });

    it('put the focus on Cancel, so Enter confirms nothing', async () => {
        open(['publish']);
        await press('Publish');
        await new Promise((resolve) => setTimeout(resolve, 50));

        expect(document.activeElement).toBe(cancelButton());

        // Enter on a focused button is a click on it, which is the Cancel.
        document.activeElement!.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }),
        );
        await flushPromises();

        expect(post).not.toHaveBeenCalled();
    });

    it('give the focus back to the button that opened the dialog', async () => {
        open(['publish']);

        const button = wrapper!
            .findAll('button')
            .find((candidate) => candidate.text() === 'Publish')!;

        (button.element as HTMLButtonElement).focus();
        await button.trigger('click');
        await flushPromises();
        cancelButton()!.click();
        await new Promise((resolve) => setTimeout(resolve, 50));

        expect(document.activeElement).toBe(button.element);
    });

    it('warn before a start that is more than a day away, and still allow it', async () => {
        open(['start']);
        await press('Start');

        const warning = document.body.querySelector(
            '[data-test="transition-warning"]',
        );

        expect(warning?.textContent).toContain('SX31 starts on');
        expect(confirmButton()!.disabled).toBe(false);
    });

    it('do not warn before a start that is imminent', async () => {
        open(['start'], new Date(Date.now() + 3_600_000).toISOString());
        await press('Start');

        expect(
            document.body.querySelector('[data-test="transition-warning"]'),
        ).toBeNull();
    });

    it.each([
        ['Conclude', 'conclude'],
        ['Archive', 'archive'],
    ])(
        'keep %s disabled until the event name is typed, ignoring case and spaces',
        async (label, transition) => {
            open([transition]);
            await press(label);

            expect(confirmButton()!.disabled).toBe(true);

            await type('transition-name', 'SX3');
            expect(confirmButton()!.disabled).toBe(true);

            await type('transition-name', '  sx31 ');
            expect(confirmButton()!.disabled).toBe(false);

            confirmButton()!.click();
            await flushPromises();

            expect(post).toHaveBeenCalledTimes(1);
            expect(post.mock.calls[0][0]).toBe(
                `/admin/events/ev1/${transition}`,
            );
        },
    );

    it('take the cancellation reason in the dialog instead of window.prompt', async () => {
        const prompt = vi.spyOn(window, 'prompt');

        open(['cancel']);
        await press('Cancel event');

        expect(prompt).not.toHaveBeenCalled();
        expect(confirmButton()!.disabled).toBe(true);

        await type('transition-name', 'sx31');
        expect(confirmButton()!.disabled).toBe(true);

        await type('transition-reason', 'venue-unavailable');
        expect(confirmButton()!.disabled).toBe(false);

        confirmButton()!.click();
        await flushPromises();

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/admin/events/ev1/cancel');
        expect(post.mock.calls[0][1]).toEqual({
            reason_code: 'venue-unavailable',
        });
    });

    it('do not confirm on Enter inside the typed-name field', async () => {
        open(['conclude']);
        await press('Conclude');
        await type('transition-name', 'SX31');

        document.body.querySelector('#transition-name')!.dispatchEvent(
            new KeyboardEvent('keydown', {
                key: 'Enter',
                bubbles: true,
                cancelable: true,
            }),
        );
        await flushPromises();

        expect(post).not.toHaveBeenCalled();
    });
});
