// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { category, element, hall } from '../plan/__fixtures__/orientationPlan';

/**
 * The public seat plan's seat card (D-RES-16, D-RES-18, ADR-0093) through the
 * block: what a tap, Enter or a click in the list opens, what it says for each
 * state and each privacy setting, the guest's link against the signed-in
 * viewer's, the popover on a wide screen and the sheet on a narrow one, and
 * where the focus goes on Escape. The network is stubbed.
 */
const page = vi.hoisted(() => ({
    props: { auth: { user: null as null | { id: string } } },
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => page,
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
}));
vi.mock('@/lib/datetime', () => ({
    formatTime: () => '12:34',
}));

import PublicSeatplanBlock from './PublicSeatplanBlock.vue';

const urls = {
    planUrl: '/seatplans/e1/plan-1',
    occupancyUrl: '/seatplans/e1/plan-1/occupancy',
    mineUrl: '/my/seatplans/e1/plan-1',
    profileLinksUrl: '/my/seatplans/e1/plan-1/profile-links',
};

const props = {
    found: true,
    planName: 'Hall',
    floorLabel: null as string | null,
    showLegend: true,
    showStations: true,
    showAnnotations: true,
    ...urls,
};

type Reply = { status: number; body?: unknown } | Error;

let calls: string[] = [];
let replies: Record<string, Reply | (() => Reply)>;
let wide = true;
let mounted: ReturnType<typeof mount>[] = [];

function respond(reply: Reply): Response {
    if (reply instanceof Error) {
        throw reply;
    }

    return {
        ok: reply.status >= 200 && reply.status < 300,
        status: reply.status,
        json: async () => reply.body,
    } as Response;
}

const occupancy = (body: Record<string, unknown>): Reply => ({
    status: 200,
    body: { eventId: 'e1', planId: 'plan-1', ...body },
});

beforeEach(() => {
    calls = [];
    wide = true;
    page.props.auth.user = null;
    replies = {
        [urls.planUrl]: {
            status: 200,
            body: { eventId: 'e1', plan: hall, categories: [category] },
        },
        [urls.occupancyUrl]: occupancy({
            places: { a1: 'free', a2: 'occupied' },
        }),
        [urls.mineUrl]: {
            status: 200,
            body: { placeIds: [], pickerUrl: null },
        },
    };
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string) => {
            calls.push(url);
            const key = url.split('?')[0];
            const reply = replies[key];

            return respond(
                typeof reply === 'function'
                    ? reply()
                    : (reply ?? { status: 404 }),
            );
        }),
    );
    vi.stubGlobal('matchMedia', (query: string) => ({
        matches: wide,
        media: query,
        addEventListener: () => undefined,
        removeEventListener: () => undefined,
        addListener: () => undefined,
        removeListener: () => undefined,
    }));
});

afterEach(() => {
    mounted.forEach((wrapper) => wrapper.unmount());
    mounted = [];
    document.body.innerHTML = '';
    vi.unstubAllGlobals();
});

async function mountBlock() {
    const wrapper = mount(PublicSeatplanBlock, {
        props,
        attachTo: document.body,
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
    mounted.push(wrapper);
    await flushPromises();

    return wrapper;
}

/** Enter on a focused place, the keyboard path to the card. */
async function openWithEnter(
    wrapper: Awaited<ReturnType<typeof mountBlock>>,
    id: string,
) {
    const place = wrapper.get(`[data-place-id="${id}"]`).element as SVGElement;
    place.focus();
    place.dispatchEvent(
        new KeyboardEvent('keydown', {
            key: 'Enter',
            bubbles: true,
            cancelable: true,
        }),
    );
    await flushPromises();
    await new Promise((resolve) => setTimeout(resolve, 0));
    await flushPromises();
}

async function closeWithEscape() {
    document.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    );
    await flushPromises();
    await new Promise((resolve) => setTimeout(resolve, 10));
    await flushPromises();
}

const card = () => document.body.querySelector('[data-seat-card]');
const text = (selector: string) =>
    card()?.querySelector(selector)?.textContent?.replace(/\s+/g, ' ').trim();

describe('the seat card: what it says', () => {
    it('opens on a place and says its label, category and that it is free', async () => {
        const wrapper = await mountBlock();

        expect(card()).toBeNull();

        await openWithEnter(wrapper, 'a1');

        expect(card()).not.toBeNull();
        expect(card()?.querySelector('h2')?.textContent?.trim()).toBe('A-1');
        expect(card()?.textContent).toContain('Standard');
        expect(text('[data-seat-card-state]')).toBe('Free');
        expect(card()?.querySelector('[data-seat-card-handle]')).toBeNull();
        expect(card()?.querySelector('[data-seat-card-row]')).toBeNull();
    });

    it('says only "Taken" for an occupied place nobody may be named on', async () => {
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a2');

        expect(text('[data-seat-card-state]')).toBe('Taken');
        expect(card()?.querySelector('[data-seat-card-handle]')).toBeNull();
        expect(card()?.textContent).not.toContain('@');
    });

    it('says only "Taken" when names are on but this person did not agree: there is no entry for them', async () => {
        replies[urls.occupancyUrl] = occupancy({
            places: { a1: 'occupied', a2: 'occupied' },
            namesEnabled: true,
            names: { a1: { username: 'berta', profileUrl: null } },
        });
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a2');

        expect(text('[data-seat-card-state]')).toBe('Taken');
        expect(card()?.querySelector('[data-seat-card-handle]')).toBeNull();
    });

    it('names the occupant and links the guest link of the shared answer', async () => {
        replies[urls.occupancyUrl] = occupancy({
            places: { a1: 'occupied', a2: 'free' },
            namesEnabled: true,
            names: { a1: { username: 'berta', profileUrl: '/u/berta' } },
        });
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a1');

        const link = card()?.querySelector<HTMLAnchorElement>(
            '[data-seat-card-profile]',
        );

        expect(text('[data-seat-card-handle]')).toBe('@berta');
        expect(link?.getAttribute('href')).toBe('/u/berta');
        expect(link?.getAttribute('aria-label')).toBe('Profile of @berta');
        // A guest asks nobody for anything.
        expect(calls.some((url) => url.includes('profile-links'))).toBe(false);
    });

    it('names the occupant without a link where the guest may not open the profile', async () => {
        replies[urls.occupancyUrl] = occupancy({
            places: { a1: 'occupied', a2: 'free' },
            namesEnabled: true,
            names: { a1: { username: 'berta', profileUrl: null } },
        });
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a1');

        expect(text('[data-seat-card-handle]')).toBe('@berta');
        expect(card()?.querySelector('a')).toBeNull();
    });

    it('says a place of a booked row is blocked by a row ticket, with the row, the group name and the holder of a picked seat', async () => {
        replies[urls.occupancyUrl] = occupancy({
            places: { a1: 'blocked', a2: 'blocked' },
            namesEnabled: true,
            names: { a1: { username: 'berta', profileUrl: null } },
            rowBlocks: [
                {
                    placeIds: ['a1', 'a2'],
                    groupName: 'Clan XY',
                    rowLabel: 'Row C',
                },
            ],
        });
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a1');

        expect(text('[data-seat-card-state]')).toBe('Blocked by row ticket');
        expect(text('[data-seat-card-row]')).toBe('Row C');
        expect(text('[data-seat-card-group]')).toBe('Clan XY');
        expect(text('[data-seat-card-handle]')).toBe('@berta');
        expect(card()?.textContent).toContain('Row ticket');
    });

    it('keeps the group name and the holder out while the event keeps names off, and still names the row', async () => {
        replies[urls.occupancyUrl] = occupancy({
            places: { a1: 'blocked', a2: 'blocked' },
            namesEnabled: false,
            names: {},
            rowBlocks: [
                { placeIds: ['a1', 'a2'], groupName: null, rowLabel: 'Row C' },
            ],
        });
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a2');

        expect(text('[data-seat-card-row]')).toBe('Row C');
        expect(card()?.querySelector('[data-seat-card-group]')).toBeNull();
        expect(card()?.querySelector('[data-seat-card-handle]')).toBeNull();
    });

    it('shows a row ticket without a group name, and without a row label from an older answer', async () => {
        replies[urls.occupancyUrl] = occupancy({
            places: { a1: 'blocked', a2: 'blocked' },
            rowBlocks: [{ placeIds: ['a1', 'a2'], groupName: null }],
        });
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a1');

        expect(text('[data-seat-card-state]')).toBe('Blocked by row ticket');
        expect(card()?.querySelector('[data-seat-card-row]')).toBeNull();
        expect(card()?.querySelector('[data-seat-card-group]')).toBeNull();
    });

    it('says an ordinary blocked place is unavailable', async () => {
        replies[urls.occupancyUrl] = occupancy({
            places: { a1: 'blocked', a2: 'free' },
        });
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a1');

        expect(text('[data-seat-card-state]')).toBe('Unavailable');
    });

    it('follows the next answer: a place that is taken meanwhile reads taken', async () => {
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a1');
        expect(text('[data-seat-card-state]')).toBe('Free');

        replies[urls.occupancyUrl] = occupancy({
            places: { a1: 'occupied', a2: 'occupied' },
        });
        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Refresh')!
            .trigger('click');
        await flushPromises();

        expect(text('[data-seat-card-state]')).toBe('Taken');
    });
});

describe("the seat card: the signed-in viewer's link (D-RES-18)", () => {
    const named = () => {
        replies[urls.occupancyUrl] = occupancy({
            places: { a1: 'occupied', a2: 'occupied' },
            namesEnabled: true,
            names: {
                a1: { username: 'berta', profileUrl: null },
                a2: { username: 'carl', profileUrl: '/u/carl' },
            },
        });
    };

    it("asks the viewer's endpoint for the handle on the card, once, and links what it says", async () => {
        page.props.auth.user = { id: 'u1' };
        named();
        replies[urls.profileLinksUrl] = {
            status: 200,
            body: { links: { berta: '/u/berta' } },
        };
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a1');

        expect(calls.filter((url) => url.includes('profile-links'))).toEqual([
            `${urls.profileLinksUrl}?handles[]=berta`,
        ]);
        expect(
            card()
                ?.querySelector('[data-seat-card-profile]')
                ?.getAttribute('href'),
        ).toBe('/u/berta');

        // The same card again asks nothing new.
        await closeWithEscape();
        await openWithEnter(wrapper, 'a1');
        expect(
            calls.filter((url) => url.includes('profile-links')),
        ).toHaveLength(1);
    });

    it("lets the viewer's answer take a guest link away", async () => {
        page.props.auth.user = { id: 'u1' };
        named();
        replies[urls.profileLinksUrl] = {
            status: 200,
            body: { links: { carl: null } },
        };
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a2');

        expect(text('[data-seat-card-handle]')).toBe('@carl');
        expect(card()?.querySelector('a')).toBeNull();
    });

    it('keeps the guest link when the endpoint refuses or fails, and asks again next time', async () => {
        page.props.auth.user = { id: 'u1' };
        named();
        replies[urls.profileLinksUrl] = { status: 429 };
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a2');

        expect(
            card()
                ?.querySelector('[data-seat-card-profile]')
                ?.getAttribute('href'),
        ).toBe('/u/carl');

        await closeWithEscape();
        replies[urls.profileLinksUrl] = new Error('offline');
        await openWithEnter(wrapper, 'a2');

        expect(
            calls.filter((url) => url.includes('profile-links')),
        ).toHaveLength(2);
        expect(
            card()
                ?.querySelector('[data-seat-card-profile]')
                ?.getAttribute('href'),
        ).toBe('/u/carl');
    });

    it('asks nothing for a place without a handle', async () => {
        page.props.auth.user = { id: 'u1' };
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a2');

        expect(calls.some((url) => url.includes('profile-links'))).toBe(false);
    });

    it('asks nothing of a block cached before the seat card had an address for it', async () => {
        page.props.auth.user = { id: 'u1' };
        named();
        const wrapper = mount(PublicSeatplanBlock, {
            props: { ...props, profileLinksUrl: undefined },
            attachTo: document.body,
            global: { mocks: { $t: (key: string) => key } },
        });
        mounted.push(wrapper);
        await flushPromises();

        await openWithEnter(wrapper, 'a2');

        expect(calls.some((url) => url.includes('profile-links'))).toBe(false);
    });
});

describe("the list: the signed-in viewer's links (D-RES-19)", () => {
    const named = () => {
        replies[urls.occupancyUrl] = occupancy({
            places: { a1: 'occupied', a2: 'occupied' },
            namesEnabled: true,
            names: {
                a1: { username: 'berta', profileUrl: null },
                a2: { username: 'carl', profileUrl: '/u/carl' },
            },
        });
    };
    const profileCalls = () =>
        calls.filter((url) => url.includes('profile-links'));
    const showList = async (
        wrapper: Awaited<ReturnType<typeof mountBlock>>,
    ) => {
        await wrapper
            .findAll('button')
            .find((button) => /list/.test(button.text()))!
            .trigger('click');
        await flushPromises();
    };
    const listLink = (
        wrapper: Awaited<ReturnType<typeof mountBlock>>,
        placeId: string,
    ) =>
        wrapper
            .find(`[data-list-place-id="${placeId}"] [data-list-place-name] a`)
            .element.getAttribute('href');
    const hasListLink = (
        wrapper: Awaited<ReturnType<typeof mountBlock>>,
        placeId: string,
    ) =>
        wrapper
            .find(`[data-list-place-id="${placeId}"] [data-list-place-name] a`)
            .exists();

    it('asks once for the handles on the list when it opens, and links what the endpoint says', async () => {
        page.props.auth.user = { id: 'u1' };
        named();
        replies[urls.profileLinksUrl] = {
            status: 200,
            body: { links: { berta: '/u/berta', carl: null } },
        };
        const wrapper = await mountBlock();

        expect(profileCalls()).toEqual([]);

        await showList(wrapper);

        expect(profileCalls()).toEqual([
            `${urls.profileLinksUrl}?handles[]=berta&handles[]=carl`,
        ]);
        // berta had no guest link and now has one; carl's guest link is taken away.
        expect(listLink(wrapper, 'a1')).toBe('/u/berta');
        expect(hasListLink(wrapper, 'a2')).toBe(false);
        expect(
            wrapper
                .get('[data-list-place-id="a2"] [data-list-place-name]')
                .text(),
        ).toBe('@carl');

        // Closing and opening the list again asks nothing new.
        await showList(wrapper);
        await showList(wrapper);
        expect(profileCalls()).toHaveLength(1);
    });

    it("asks a guest nothing and leaves the shared answer's links on the list", async () => {
        named();
        const wrapper = await mountBlock();

        await showList(wrapper);

        expect(profileCalls()).toEqual([]);
        expect(hasListLink(wrapper, 'a1')).toBe(false);
        expect(listLink(wrapper, 'a2')).toBe('/u/carl');
    });

    it('keeps the guest links on the list when the endpoint fails, and asks again when the list is opened again', async () => {
        page.props.auth.user = { id: 'u1' };
        named();
        replies[urls.profileLinksUrl] = { status: 429 };
        const wrapper = await mountBlock();

        await showList(wrapper);

        expect(profileCalls()).toHaveLength(1);
        expect(hasListLink(wrapper, 'a1')).toBe(false);
        expect(listLink(wrapper, 'a2')).toBe('/u/carl');

        replies[urls.profileLinksUrl] = {
            status: 200,
            body: { links: { berta: '/u/berta', carl: '/u/carl' } },
        };
        await showList(wrapper);
        await showList(wrapper);

        expect(profileCalls()).toHaveLength(2);
        expect(listLink(wrapper, 'a1')).toBe('/u/berta');
    });

    it('asks nothing of a block cached before the endpoint had an address', async () => {
        page.props.auth.user = { id: 'u1' };
        named();
        const wrapper = mount(PublicSeatplanBlock, {
            props: { ...props, profileLinksUrl: undefined },
            attachTo: document.body,
            global: { mocks: { $t: (key: string) => key } },
        });
        mounted.push(wrapper);
        await flushPromises();

        await showList(wrapper);

        expect(profileCalls()).toEqual([]);
        expect(listLink(wrapper, 'a2')).toBe('/u/carl');
    });

    it('asks nothing for the places nobody is named on', async () => {
        page.props.auth.user = { id: 'u1' };
        replies[urls.occupancyUrl] = occupancy({
            places: { a1: 'occupied', a2: 'free' },
            namesEnabled: true,
            names: {},
        });
        const wrapper = await mountBlock();

        await showList(wrapper);

        expect(profileCalls()).toEqual([]);
    });

    it('asks again when a refresh replaces the names, and drops a link the new answer takes away', async () => {
        page.props.auth.user = { id: 'u1' };
        named();
        replies[urls.profileLinksUrl] = {
            status: 200,
            body: { links: { berta: '/u/berta', carl: '/u/carl' } },
        };
        const wrapper = await mountBlock();
        await showList(wrapper);

        expect(listLink(wrapper, 'a1')).toBe('/u/berta');

        // Berta's profile has changed audience; carl is gone from the plan.
        replies[urls.occupancyUrl] = occupancy({
            places: { a1: 'occupied', a2: 'free' },
            namesEnabled: true,
            names: { a1: { username: 'berta', profileUrl: null } },
        });
        replies[urls.profileLinksUrl] = {
            status: 200,
            body: { links: { berta: null } },
        };
        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Refresh')!
            .trigger('click');
        await flushPromises();

        expect(profileCalls().map((url) => url.split('?')[1])).toEqual([
            'handles[]=berta&handles[]=carl',
            'handles[]=berta',
        ]);
        expect(hasListLink(wrapper, 'a1')).toBe(false);
    });

    it('asks for a long list in calls of at most 25 handles', async () => {
        page.props.auth.user = { id: 'u1' };
        const places = Array.from({ length: 60 }, (_, i) => `p${i}`);
        replies[urls.planUrl] = {
            status: 200,
            body: {
                eventId: 'e1',
                plan: {
                    ...hall,
                    document: {
                        ...hall.document,
                        elements: [
                            ...hall.document.elements,
                            ...places.map((id, i) =>
                                element({
                                    id,
                                    kind: 'place',
                                    parentId: 'row',
                                    ref: `P-${i}`,
                                    label: `P-${i}`,
                                    resourceTypeId: category.id,
                                }),
                            ),
                        ],
                    },
                },
                categories: [category],
            },
        };
        replies[urls.occupancyUrl] = occupancy({
            places: Object.fromEntries(places.map((id) => [id, 'occupied'])),
            namesEnabled: true,
            names: Object.fromEntries(
                places.map((id, i) => [
                    id,
                    { username: `user${i}`, profileUrl: null },
                ]),
            ),
        });
        replies[urls.profileLinksUrl] = () => ({
            status: 200,
            body: { links: {} },
        });
        const wrapper = await mountBlock();

        await showList(wrapper);

        const asked = profileCalls().map(
            (url) => url.split('?')[1].split('&').length,
        );

        expect(asked).toEqual([25, 25, 10]);
        expect(
            new Set(
                profileCalls()
                    .join('&')
                    .match(/user\d+/g),
            ).size,
        ).toBe(60);
    });

    it('puts the open card’s handle first and asks for it once, however it was opened', async () => {
        page.props.auth.user = { id: 'u1' };
        named();
        replies[urls.profileLinksUrl] = {
            status: 200,
            body: { links: { berta: '/u/berta', carl: '/u/carl' } },
        };
        const wrapper = await mountBlock();

        await openWithEnter(wrapper, 'a2');
        await showList(wrapper);

        // The card's handle was asked for when it opened; the list adds the others.
        expect(profileCalls().map((url) => url.split('?')[1])).toEqual([
            'handles[]=carl',
            'handles[]=berta',
        ]);
        expect(listLink(wrapper, 'a1')).toBe('/u/berta');
    });

    it('asks again for the card’s handle after a refresh, with the list closed', async () => {
        page.props.auth.user = { id: 'u1' };
        named();
        replies[urls.profileLinksUrl] = {
            status: 200,
            body: { links: { berta: '/u/berta' } },
        };
        const wrapper = await mountBlock();
        await openWithEnter(wrapper, 'a1');

        expect(
            card()
                ?.querySelector('[data-seat-card-profile]')
                ?.getAttribute('href'),
        ).toBe('/u/berta');

        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Refresh')!
            .trigger('click');
        await flushPromises();

        expect(profileCalls()).toHaveLength(2);
        expect(
            card()
                ?.querySelector('[data-seat-card-profile]')
                ?.getAttribute('href'),
        ).toBe('/u/berta');
    });
});

describe('the seat card: layout and keyboard', () => {
    it('is a popover on a wide screen and a bottom sheet on a narrow one', async () => {
        const popover = await mountBlock();
        await openWithEnter(popover, 'a1');
        expect(card()?.getAttribute('data-seat-card-layout')).toBe('popover');
        expect(card()?.getAttribute('role')).toBe('dialog');
        expect(card()?.getAttribute('aria-label')).toBe('A-1');

        popover.unmount();
        mounted = [];
        document.body.innerHTML = '';
        wide = false;

        const sheet = await mountBlock();
        await openWithEnter(sheet, 'a1');
        expect(card()?.getAttribute('data-seat-card-layout')).toBe('sheet');
        expect(card()?.textContent).toContain('A-1');
        expect(text('[data-seat-card-state]')).toBe('Free');
    });

    it('closes on Escape and gives the focus back to the place it came from', async () => {
        const wrapper = await mountBlock();
        const place = wrapper.get('[data-place-id="a1"]').element;

        await openWithEnter(wrapper, 'a1');
        expect(card()).not.toBeNull();

        await closeWithEscape();

        expect(card()).toBeNull();
        expect(document.activeElement).toBe(place);
    });

    it('closes with its button, and the sheet gives the focus back the same way', async () => {
        wide = false;
        const wrapper = await mountBlock();
        const place = wrapper.get('[data-place-id="a2"]').element;

        await openWithEnter(wrapper, 'a2');

        const close = [...document.body.querySelectorAll('button')].find(
            (button) => button.textContent?.includes('Close'),
        );
        close?.click();
        await flushPromises();
        await new Promise((resolve) => setTimeout(resolve, 10));
        await flushPromises();

        expect(card()).toBeNull();
        expect(document.activeElement).toBe(place);
    });

    it('opens from the list as well: a button on the label of each place', async () => {
        replies[urls.occupancyUrl] = occupancy({
            places: { a1: 'occupied', a2: 'free' },
            namesEnabled: true,
            names: { a1: { username: 'berta', profileUrl: '/u/berta' } },
        });
        const wrapper = await mountBlock();
        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Show as list')!
            .trigger('click');

        const button = wrapper.get(
            '[data-list-place-id="a1"] [data-list-place-inspect]',
        );
        expect(button.attributes('aria-label')).toBe('Details of A-1');
        await button.trigger('click');
        await flushPromises();
        await new Promise((resolve) => setTimeout(resolve, 0));
        await flushPromises();

        expect(card()?.querySelector('h2')?.textContent?.trim()).toBe('A-1');
        expect(text('[data-seat-card-handle]')).toBe('@berta');
    });
});
