// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { category, element, hall } from '../plan/__fixtures__/orientationPlan';

/**
 * The `public-seatplan` block (D-RES-07) against a stubbed network and an
 * Inertia stub: what a guest and a signed-in viewer get, what the three
 * fetches ask for, and the states a visitor can land in — loading, ready,
 * the plan withdrawn, a failure with a retry.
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

type Occupancy = Record<string, 'free' | 'occupied' | 'blocked'>;

const urls = {
    planUrl: '/seatplans/e1/plan-1',
    occupancyUrl: '/seatplans/e1/plan-1/occupancy',
    mineUrl: '/my/seatplans/e1/plan-1',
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

const planBody = {
    eventId: 'e1',
    plan: hall,
    categories: [category],
};

type Reply = { status: number; body?: unknown } | Error;

let calls: { url: string; init: RequestInit }[] = [];
let replies: Record<string, Reply | (() => Reply)>;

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

beforeEach(() => {
    calls = [];
    page.props.auth.user = null;
    replies = {
        [urls.planUrl]: { status: 200, body: planBody },
        [urls.occupancyUrl]: {
            status: 200,
            body: {
                eventId: 'e1',
                planId: 'plan-1',
                places: { a1: 'free', a2: 'occupied' } satisfies Occupancy,
            },
        },
        [urls.mineUrl]: {
            status: 200,
            body: { placeIds: ['a1'], pickerUrl: '/my/admissions/t1/seat' },
        },
    };
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string, init: RequestInit) => {
            calls.push({ url, init });
            const reply = replies[url];

            return respond(
                typeof reply === 'function'
                    ? reply()
                    : (reply ?? { status: 404 }),
            );
        }),
    );
});

afterEach(() => {
    vi.unstubAllGlobals();
});

async function mountBlock(overrides: Record<string, unknown> = {}) {
    const wrapper = mount(PublicSeatplanBlock, {
        props: { ...props, ...overrides },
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
    await flushPromises();

    return wrapper;
}

describe('PublicSeatplanBlock', () => {
    it('renders nothing for a plan that is not found, and fetches nothing', async () => {
        const wrapper = await mountBlock({ found: false });

        expect(wrapper.find('section').exists()).toBe(false);
        expect(calls).toEqual([]);
    });

    it('shows a loading placeholder first and the plan once it has arrived', async () => {
        const wrapper = mount(PublicSeatplanBlock, {
            props,
            global: { mocks: { $t: (key: string) => key } },
        });

        expect(wrapper.get('[role="status"]').attributes('aria-label')).toBe(
            'Loading the seating plan',
        );
        expect(wrapper.find('svg').exists()).toBe(false);

        await flushPromises();

        expect(wrapper.find('svg').exists()).toBe(true);
        expect(wrapper.get('h2').text()).toBe('Hall');
    });

    it('fetches the plan and the occupancy for a guest, and nothing of the viewer', async () => {
        const wrapper = await mountBlock();

        expect(calls.map((call) => call.url).sort()).toEqual(
            [urls.occupancyUrl, urls.planUrl].sort(),
        );

        for (const call of calls) {
            expect(call.init.headers).toEqual({ Accept: 'application/json' });
        }

        expect(wrapper.find('[data-seatplan-own]').text()).toBe('');
        expect(wrapper.find('a').exists()).toBe(false);
    });

    it('draws the occupancy and speaks the free count', async () => {
        const wrapper = await mountBlock();

        expect(wrapper.get('[data-seatplan-summary]').text()).toBe(
            ':free of :total places are free'
                .replace(':free', '1')
                .replace(':total', '2'),
        );
        expect(
            wrapper.get('[data-place-id="a1"]').attributes('data-state'),
        ).toBe('free');
        expect(
            wrapper.get('[data-place-id="a2"]').attributes('data-state'),
        ).toBe('taken');
        expect(wrapper.get('svg').attributes('aria-label')).toContain(
            'Seating plan Hall.',
        );
    });

    it('names the floor in the heading when the plan has one', async () => {
        const wrapper = await mountBlock({ floorLabel: 'Ground floor' });

        expect(wrapper.get('h2').text()).toBe('Hall — Ground floor');
    });

    it('asks a signed-in viewer for their own seat, highlights it and links the picker', async () => {
        page.props.auth.user = { id: 'u1' };

        const wrapper = await mountBlock();

        expect(calls.map((call) => call.url)).toContain(urls.mineUrl);
        expect(
            wrapper.get('[data-place-id="a1"]').attributes('data-state'),
        ).toBe('mine');
        expect(wrapper.get('[data-seatplan-own]').text()).toContain(
            'Your place: A-1',
        );
        expect(wrapper.get('[data-seatplan-own] a').attributes('href')).toBe(
            '/my/admissions/t1/seat',
        );
        expect(wrapper.get('[data-seatplan-own] a').text()).toBe(
            'Go to the seat picker',
        );
        expect(wrapper.find('[data-legend="mine"]').exists()).toBe(true);
    });

    it('keeps the plan when the own-seat fetch is refused', async () => {
        page.props.auth.user = { id: 'u1' };
        replies[urls.mineUrl] = { status: 401 };

        const wrapper = await mountBlock();

        expect(wrapper.find('svg').exists()).toBe(true);
        expect(
            wrapper.get('[data-place-id="a1"]').attributes('data-state'),
        ).toBe('free');
        expect(wrapper.find('[data-seatplan-own] a').exists()).toBe(false);
    });

    it('offers the picker to a holder who has not chosen a seat yet, without a highlight', async () => {
        page.props.auth.user = { id: 'u1' };
        replies[urls.mineUrl] = {
            status: 200,
            body: { placeIds: [], pickerUrl: '/my/admissions/t1/seat' },
        };

        const wrapper = await mountBlock();

        expect(wrapper.get('[data-seatplan-own] a').attributes('href')).toBe(
            '/my/admissions/t1/seat',
        );
        expect(wrapper.text()).not.toContain('Your place');
        expect(wrapper.find('[data-legend="mine"]').exists()).toBe(false);
    });

    it('hides the stations and the annotations a block was told not to show', async () => {
        replies[urls.planUrl] = {
            status: 200,
            body: {
                ...planBody,
                plan: {
                    ...hall,
                    document: {
                        ...hall.document,
                        elements: [
                            ...hall.document.elements,
                            element({
                                id: 'desk',
                                kind: 'station',
                                label: 'Infopoint',
                                stationType: 'infopoint',
                                active: true,
                            }),
                        ],
                    },
                },
            },
        };

        const shown = await mountBlock();
        const hidden = await mountBlock({
            showStations: false,
            showAnnotations: false,
        });

        expect(shown.find('[data-station-id="desk"]').exists()).toBe(true);
        expect(shown.text()).toContain('Exit');
        expect(hidden.find('[data-station-id="desk"]').exists()).toBe(false);
        expect(hidden.text()).not.toContain('Exit');
    });

    it('keeps the free count, the key and the refresh while the event is not over', async () => {
        const wrapper = await mountBlock();

        expect(wrapper.get('[data-seatplan-summary]').text()).toContain(
            'places are free',
        );
        expect(wrapper.find('[data-legend="free"]').exists()).toBe(true);
        expect(wrapper.find('[data-seatplan-freshness]').exists()).toBe(true);
    });

    it('says how many places were taken once the event has ended, and has nothing to refresh', async () => {
        replies[urls.planUrl] = {
            status: 200,
            body: { ...planBody, ended: true },
        };

        const wrapper = await mountBlock();

        expect(wrapper.get('[data-seatplan-summary]').text()).toBe(
            ':occupied of :total places were taken'
                .replace(':occupied', '1')
                .replace(':total', '2'),
        );
        expect(wrapper.find('[data-legend="taken"]').exists()).toBe(true);
        expect(wrapper.find('[data-seatplan-freshness]').exists()).toBe(false);
        expect(
            wrapper.get('[data-place-id="a2"]').attributes('data-state'),
        ).toBe('taken');
    });

    it('claims nothing about an ended event nobody is known to have sat at', async () => {
        replies[urls.planUrl] = {
            status: 200,
            body: { ...planBody, ended: true },
        };
        replies[urls.occupancyUrl] = {
            status: 200,
            body: { places: { a1: 'free', a2: 'free' } },
        };

        const wrapper = await mountBlock();

        expect(wrapper.find('[data-seatplan-summary]').exists()).toBe(false);
        expect(wrapper.find('[data-legend]').exists()).toBe(false);
        expect(wrapper.find('svg').exists()).toBe(true);
    });

    it('leaves out the key when the block says so', async () => {
        const wrapper = await mountBlock({ showLegend: false });

        expect(wrapper.find('[data-legend]').exists()).toBe(false);
        expect(wrapper.find('svg').exists()).toBe(true);
    });

    it('says what each state looks like, with counts, in words', async () => {
        const wrapper = await mountBlock();

        expect(wrapper.get('[data-legend="free"]').text()).toBe('Free (1)');
        expect(wrapper.get('[data-legend="taken"]').text()).toBe('Taken (1)');
        expect(wrapper.find('[data-legend="unavailable"]').exists()).toBe(
            false,
        );
        expect(wrapper.text()).toContain('Standard');
    });

    it('keeps the list of places behind one button, off by default, and moves focus into it', async () => {
        const wrapper = await mountBlock();
        const button = wrapper
            .findAll('button')
            .find((candidate) => candidate.text() === 'Show as list');

        expect(button).toBeDefined();
        expect(button!.attributes('aria-expanded')).toBe('false');
        expect(wrapper.find('[data-list-place-id]').exists()).toBe(false);

        await button!.trigger('click');

        expect(button!.attributes('aria-expanded')).toBe('true');
        expect(button!.text()).toBe('Hide the list');
        const items = wrapper.findAll('[data-list-place-id]');
        expect(items.map((item) => item.text())).toEqual([
            expect.stringContaining('A-1'),
            expect.stringContaining('A-2'),
        ]);
        // A list of text whose one control per place is its label, which opens
        // the place's card (D-RES-16): nothing else in it is a button.
        const controls = wrapper.findAll(
            '#' + button!.attributes('aria-controls') + ' button',
        );
        expect(controls).toHaveLength(2);
        expect(
            controls.every((control) =>
                control.attributes().hasOwnProperty('data-list-place-inspect'),
            ),
        ).toBe(true);
    });

    it('says "Blocked by row ticket" on the places a row ticket holds, with the group name only when the answer carries it (ADR-0090)', async () => {
        replies[urls.occupancyUrl] = {
            status: 200,
            body: {
                eventId: 'e1',
                planId: 'plan-1',
                places: { a1: 'blocked', a2: 'blocked' },
                namesEnabled: true,
                names: { a1: { username: 'berta', profileUrl: null } },
                rowBlocks: [{ placeIds: ['a1', 'a2'], groupName: 'Clan XY' }],
            },
        };

        const wrapper = await mountBlock();

        // Both places are drawn as blocked, and say who blocked them and what they are called.
        expect(
            wrapper.get('[data-place-id="a1"]').attributes('data-state'),
        ).toBe('unavailable');
        expect(wrapper.get('[data-place-id="a1"] title').text()).toBe(
            'A-1: Blocked by row ticket · Clan XY · @berta',
        );
        expect(wrapper.get('[data-place-id="a2"] title').text()).toBe(
            'A-2: Blocked by row ticket · Clan XY',
        );
        expect(wrapper.get('[data-legend="row-blocked"]').text()).toBe(
            'Blocked by row ticket (2)',
        );
        expect(wrapper.find('[data-legend="unavailable"]').exists()).toBe(
            false,
        );
    });

    it('says only "Blocked by row ticket" while the event keeps names off', async () => {
        replies[urls.occupancyUrl] = {
            status: 200,
            body: {
                eventId: 'e1',
                planId: 'plan-1',
                places: { a1: 'blocked', a2: 'blocked' },
                namesEnabled: false,
                names: {},
                rowBlocks: [{ placeIds: ['a1', 'a2'], groupName: null }],
            },
        };

        const wrapper = await mountBlock();

        expect(wrapper.get('[data-place-id="a2"] title').text()).toBe(
            'A-2: Blocked by row ticket',
        );
        expect(wrapper.html()).not.toContain('@');
    });

    it("keeps the list entry of a row ticket's place to its words, with the handle on its own line", async () => {
        replies[urls.occupancyUrl] = {
            status: 200,
            body: {
                eventId: 'e1',
                planId: 'plan-1',
                places: { a1: 'blocked', a2: 'blocked' },
                namesEnabled: true,
                names: { a1: { username: 'berta', profileUrl: null } },
                rowBlocks: [{ placeIds: ['a1', 'a2'], groupName: 'Clan XY' }],
            },
        };

        const wrapper = await mountBlock();
        await wrapper
            .findAll('button')
            .find((candidate) => candidate.text() === 'Show as list')!
            .trigger('click');

        const first = wrapper.get('[data-list-place-id="a1"]');

        expect(first.get('[data-list-place-state]').text()).toBe(
            'Blocked by row ticket · Clan XY',
        );
        expect(first.get('[data-list-place-name]').text()).toBe('@berta');
    });

    it('serves an answer from before row tickets: no blocks, an ordinary block stays unavailable', async () => {
        replies[urls.occupancyUrl] = {
            status: 200,
            body: {
                eventId: 'e1',
                planId: 'plan-1',
                places: { a1: 'blocked', a2: 'free' },
            },
        };

        const wrapper = await mountBlock();

        expect(wrapper.get('[data-legend="unavailable"]').text()).toBe(
            'Unavailable (1)',
        );
        expect(wrapper.find('[data-legend="row-blocked"]').exists()).toBe(
            false,
        );
    });

    it("outlines the viewer's own row and says so in words, apart from their own seat", async () => {
        page.props.auth.user = { id: 'u1' };
        replies[urls.occupancyUrl] = {
            status: 200,
            body: {
                eventId: 'e1',
                planId: 'plan-1',
                places: { a1: 'blocked', a2: 'blocked' },
                namesEnabled: false,
                names: {},
                rowBlocks: [{ placeIds: ['a1', 'a2'], groupName: null }],
            },
        };
        replies[urls.mineUrl] = {
            status: 200,
            body: {
                placeIds: ['a1'],
                pickerUrl: '/my/admissions/t1/seat',
                rowPlaceIds: ['a1', 'a2'],
            },
        };

        const wrapper = await mountBlock();

        expect(wrapper.find('[data-places-outline]').exists()).toBe(true);
        expect(wrapper.get('[data-seatplan-own-row]').text()).toContain(
            'Your row ticket’s row is outlined on the plan: 2 places.',
        );
        expect(wrapper.find('[data-legend="own-row"]').exists()).toBe(true);
        expect(
            wrapper.get('[data-place-id="a1"]').attributes('data-state'),
        ).toBe('mine');
        expect(
            wrapper.get('[data-place-id="a2"]').attributes('data-state'),
        ).toBe('unavailable');
    });

    it('says so when the plan was withdrawn since the page was rendered', async () => {
        replies[urls.planUrl] = { status: 404 };
        replies[urls.occupancyUrl] = { status: 404 };

        const wrapper = await mountBlock();

        expect(wrapper.text()).toContain(
            'This seating plan is not available right now.',
        );
        expect(wrapper.find('svg').exists()).toBe(false);
    });

    it('offers a retry when the network fails, and recovers', async () => {
        const failing = vi.fn(() => new Error('offline'));
        replies[urls.planUrl] = failing;

        const wrapper = await mountBlock();

        expect(wrapper.get('[role="alert"]').text()).toContain(
            'The seating plan could not be loaded.',
        );

        replies[urls.planUrl] = { status: 200, body: planBody };
        await wrapper.get('[role="alert"] button').trigger('click');
        await flushPromises();

        expect(wrapper.find('svg').exists()).toBe(true);
        expect(wrapper.find('[role="alert"]').exists()).toBe(false);
    });

    it('refreshes the occupancy on request, revalidating, and shows the new state', async () => {
        const wrapper = await mountBlock();
        const before = calls.length;

        replies[urls.occupancyUrl] = {
            status: 200,
            body: {
                eventId: 'e1',
                planId: 'plan-1',
                places: { a1: 'occupied', a2: 'occupied' } satisfies Occupancy,
            },
        };
        const refresh = wrapper
            .findAll('button')
            .find((candidate) => candidate.text() === 'Refresh');
        await refresh!.trigger('click');
        await flushPromises();

        const refreshed = calls.slice(before);

        expect(refreshed.map((call) => call.url)).toEqual([urls.occupancyUrl]);
        expect(refreshed[0].init.cache).toBe('no-cache');
        expect(
            wrapper.get('[data-place-id="a1"]').attributes('data-state'),
        ).toBe('taken');
        expect(wrapper.get('[data-seatplan-summary]').text()).toContain('0');
        expect(wrapper.text()).toContain('As of 12:34');
    });

    it('is a section named by its heading', async () => {
        const wrapper = await mountBlock();
        const section = wrapper.get('section[data-public-seatplan]');

        expect(section.attributes('aria-labelledby')).toBe(
            wrapper.get('h2').attributes('id'),
        );
    });
});

describe('PublicSeatplanBlock names (ADR-0089)', () => {
    function withNames(
        names: Record<string, { username: string; profileUrl: string | null }>,
        places: Occupancy = { a1: 'occupied', a2: 'occupied' },
    ) {
        replies[urls.occupancyUrl] = {
            status: 200,
            body: {
                eventId: 'e1',
                planId: 'plan-1',
                places,
                namesEnabled: true,
                names,
            },
        };
    }

    it('names nobody and says nothing about names while the event keeps them off', async () => {
        const wrapper = await mountBlock();

        expect(wrapper.find('[data-seat-label]').exists()).toBe(false);
        expect(wrapper.find('[data-seatplan-names-note]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('@');
    });

    it('writes the handle on the place, in its tooltip and accessible name, and says who is named', async () => {
        withNames({ a2: { username: 'berta', profileUrl: null } });

        const wrapper = await mountBlock();

        expect(
            wrapper
                .findAll('[data-seat-label]')
                .map((label) => label.attributes('data-seat-label')),
        ).toEqual(['a2']);
        expect(wrapper.get('[data-seat-label] text').text()).toBe('@berta');
        expect(
            wrapper.get('[data-place-id="a2"]').attributes('aria-label'),
        ).toBe('A-2: Taken, @berta');
        expect(
            wrapper.get('[data-place-id="a1"]').attributes('aria-label'),
        ).toBe('A-1: Taken');
        expect(wrapper.get('[data-seatplan-names-note]').text()).toBe(
            'Usernames are shown only for guests who agreed to it.',
        );
    });

    it('says that names are on even when nobody has agreed yet, and writes none', async () => {
        withNames({});

        const wrapper = await mountBlock();

        expect(wrapper.find('[data-seatplan-names-note]').exists()).toBe(true);
        expect(wrapper.find('[data-seat-label]').exists()).toBe(false);
    });

    it('lists the handle with the place, a link where a visitor may open the profile', async () => {
        withNames({
            a1: { username: 'berta', profileUrl: '/u/berta' },
            a2: { username: 'carl', profileUrl: null },
        });

        const wrapper = await mountBlock();
        await wrapper
            .findAll('button')
            .find((candidate) => candidate.text() === 'Show as list')!
            .trigger('click');

        const first = wrapper.get('[data-list-place-id="a1"]');
        const second = wrapper.get('[data-list-place-id="a2"]');

        expect(first.get('[data-list-place-name] a').attributes('href')).toBe(
            '/u/berta',
        );
        expect(second.get('[data-list-place-name]').text()).toBe('@carl');
        expect(second.find('a').exists()).toBe(false);
    });

    it('ignores names that arrive while the event keeps them off', async () => {
        replies[urls.occupancyUrl] = {
            status: 200,
            body: {
                eventId: 'e1',
                planId: 'plan-1',
                places: { a1: 'occupied', a2: 'occupied' } satisfies Occupancy,
                namesEnabled: false,
                names: { a1: { username: 'berta', profileUrl: null } },
            },
        };

        const wrapper = await mountBlock();

        expect(wrapper.find('[data-seat-label]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('berta');
    });

    it('takes a withdrawn name off the screen on the next answer, and a seat that changed hands with it', async () => {
        withNames({
            a1: { username: 'berta', profileUrl: null },
            a2: { username: 'carl', profileUrl: null },
        });

        const wrapper = await mountBlock();

        expect(wrapper.findAll('[data-seat-label]')).toHaveLength(2);

        // Berta withdrew, and Carl's seat is free again: nothing of either may stay.
        withNames({}, { a1: 'occupied', a2: 'free' });
        await wrapper
            .findAll('button')
            .find((candidate) => candidate.text() === 'Refresh')!
            .trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-seat-label]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('berta');
        expect(wrapper.text()).not.toContain('carl');
    });

    it('does not name a place the answer no longer calls occupied, even from an older name', async () => {
        withNames(
            { a2: { username: 'carl', profileUrl: null } },
            { a1: 'occupied', a2: 'free' },
        );

        const wrapper = await mountBlock();

        expect(wrapper.find('[data-seat-label]').exists()).toBe(false);
        expect(
            wrapper.get('[data-place-id="a2"]').attributes('aria-label'),
        ).toBe('A-2: Free');
    });
});
