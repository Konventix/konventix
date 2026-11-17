// @vitest-environment jsdom
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { category, element, hall } from './__fixtures__/orientationPlan';
import EmbeddedPlanView from './EmbeddedPlanView.vue';
import { memoryKey } from './planViewMemory';

/**
 * F3c (D-RES-04): the organiser's plan view where the organiser works. The
 * seat assignment and the check-in desks mount it with the places they point
 * at: it chooses the plan that holds them, keeps them in sight over a
 * remembered view, rings them, leaves the page's address bar alone, polls only
 * when the host wants it, and gives its host a slot in a tapped place's
 * details.
 */
const requests: string[] = [];

vi.mock('@inertiajs/vue3', () => ({
    useHttp: () => ({
        processing: false,
        cancel: () => undefined,
        get: (url: string) => {
            requests.push(url);

            return Promise.resolve({ places: {} });
        },
    }),
    Link: { template: '<a><slot /></a>' },
}));
vi.mock('@/routes/admin/seating/plans', () => ({
    occupancy: (id: string) => ({ url: `/occupancy/${id}` }),
}));

type Plan = Konventix.Resources.Data.PlanViewData;

const upstairs: Plan = {
    ...hall,
    id: 'plan-2',
    name: 'Upstairs',
    document: {
        ...hall.document,
        elements: [
            ...hall.document.elements.filter((e) => e.kind === 'zone'),
            element({
                id: 'b1',
                kind: 'place',
                parentId: 'zone',
                ref: 'B-1',
                x: 8000,
                y: 4500,
                resourceTypeId: 'cat-1',
            }),
        ],
    },
};

function viewData(
    overrides: Partial<Konventix.Resources.Data.PlanOrganiserViewData> = {},
): Konventix.Resources.Data.PlanOrganiserViewData {
    return {
        eventId: 'event-1',
        eventName: 'SXLan',
        plans: [hall, upstairs],
        categories: [category],
        stations: [],
        presets: [],
        selectedPlanId: 'plan-1',
        occupancy: {
            places: {
                a1: {
                    state: 'free',
                    holderType: null,
                    registrationId: null,
                    bookingId: null,
                    holderName: null,
                    holderUsername: null,
                    registrationUrl: null,
                    competitionEntries: [],
                    seatRow: null,
                },
            },
        },
        canManagePresets: false,
        ...overrides,
    };
}

function mountView(
    props: Record<string, unknown> = {},
    slots: {
        'place-actions'?: (slot: {
            place: { id: string };
            occupancy: { state: string } | undefined;
        }) => string;
    } = {},
) {
    return mount(EmbeddedPlanView, {
        props: {
            view: viewData(),
            surface: 'admission-desk',
            ...props,
        },
        slots,
        global: {
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    Object.entries(replace ?? {}).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
        attachTo: document.body,
    });
}

const sceneLabel = (wrapper: ReturnType<typeof mountView>): string =>
    wrapper.get('svg').attributes('aria-label') ?? '';

const worldTransform = (wrapper: ReturnType<typeof mountView>): string =>
    wrapper.get('svg > g').attributes('transform') ?? '';

beforeEach(() => {
    requests.length = 0;
    localStorage.clear();
    window.history.replaceState(
        {},
        '',
        '/admin/events/event-1/entrance?search=anna',
    );
});

// Every view a test mounts is unmounted after it: a view left alive keeps its
// occupancy poll running on real timers, and on a slow runner that poll
// lands in a later test's request log (main pipeline 3638, merge train 3709).
enableAutoUnmount(afterEach);

afterEach(() => {
    vi.useRealTimers();
    document.body.innerHTML = '';
});

describe('the places it points at', () => {
    it('rings them and offers to zoom in on them; without any it does neither', () => {
        const plain = mountView();

        expect(plain.findAll('[data-highlight-ring]')).toHaveLength(0);
        expect(plain.find('[data-test="zoom-to-highlights"]').exists()).toBe(
            false,
        );

        const wrapper = mountView({ highlightedPlaceIds: ['a1', 'a2'] });

        expect(wrapper.findAll('[data-highlight-ring]')).toHaveLength(2);
        expect(wrapper.get('[data-test="zoom-to-highlights"]').text()).toBe(
            'Zoom to the highlighted seats',
        );
    });

    it('chooses the plan that holds them, and leaves the plan alone that already does', async () => {
        const upstairsSeat = mountView({ highlightedPlaceIds: ['b1'] });
        await flushPromises();

        expect(sceneLabel(upstairsSeat)).toContain('Upstairs');
        expect(
            upstairsSeat
                .findAll('[data-highlight-ring]')
                .map((r) => r.attributes('data-highlight-ring')),
        ).toEqual(['b1']);

        const both = mountView({ highlightedPlaceIds: ['b1', 'a1'] });
        await flushPromises();

        expect(sceneLabel(both)).toContain('Hall');
    });

    it('follows the places when the desk selects somebody else', async () => {
        const wrapper = mountView({ highlightedPlaceIds: ['a1'] });
        await flushPromises();

        expect(sceneLabel(wrapper)).toContain('Hall');

        await wrapper.setProps({ highlightedPlaceIds: ['b1'] });
        await flushPromises();

        expect(sceneLabel(wrapper)).toContain('Upstairs');
        expect(
            wrapper
                .get('[data-highlight-ring]')
                .attributes('data-highlight-ring'),
        ).toBe('b1');
    });

    it('lets go of a remembered view that would hide the seat, and keeps one that shows it', async () => {
        // Zoomed in on the far corner of the hall the last time the desk was used.
        localStorage.setItem(
            memoryKey('event-1', 'admission-desk'),
            'plan=plan-1&x=9500&y=5200&zoom=4',
        );
        const hidden = mountView({ highlightedPlaceIds: ['a1'] });
        await flushPromises();

        // Back to the whole plan: the fitted view of the hall.
        expect(worldTransform(hidden)).toBe('translate(500 0) scale(1)');

        localStorage.setItem(
            memoryKey('event-1', 'admission-desk'),
            'plan=plan-1&x=2100&y=1600&zoom=4',
        );
        const shown = mountView({ highlightedPlaceIds: ['a1'] });
        await flushPromises();

        expect(worldTransform(shown)).toContain('scale(4)');
    });

    it('keeps the turn of a remembered view when it brings the whole plan back', async () => {
        localStorage.setItem(
            memoryKey('event-1', 'admission-desk'),
            'plan=plan-1&turns=2&x=9500&y=5200&zoom=4',
        );

        const wrapper = mountView({ highlightedPlaceIds: ['a1'] });
        await flushPromises();

        expect(wrapper.get('svg').attributes('data-quarter-turns')).toBe('2');
    });
});

describe('as an embedding', () => {
    it('leaves the address bar of the page that hosts it alone', async () => {
        vi.useFakeTimers();
        const wrapper = mountView({ highlightedPlaceIds: ['a1'] });

        await wrapper.get('[data-rotate="right"]').trigger('click');
        vi.advanceTimersByTime(1000);

        expect(window.location.search).toBe('?search=anna');
        expect(
            localStorage.getItem(memoryKey('event-1', 'admission-desk')),
        ).toContain('turns=1');
    });

    it('polls the occupancy only when the host asks for it', async () => {
        vi.useFakeTimers();
        const desk = mountView({ poll: false });
        await flushPromises();
        vi.advanceTimersByTime(60_000);

        expect(requests).toEqual([]);

        desk.unmount();
        mountView({ poll: true });
        await flushPromises();
        vi.advanceTimersByTime(15_000);

        expect(requests).toEqual(['/occupancy/plan-1']);
    });
});

describe('a tapped place', () => {
    it('opens its details with what the host puts there, told the place and who holds it', async () => {
        const seen: Array<{ place: string; state: string | undefined }> = [];
        const wrapper = mountView(
            { list: true },
            {
                'place-actions': (slot) => {
                    seen.push({
                        place: slot.place.id,
                        state: slot.occupancy?.state,
                    });

                    return 'Assign here';
                },
            },
        );

        // The place list is the keyboard path to the same details a tap opens.
        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'Accessibility')!
            .trigger('click');
        await wrapper
            .findAll('button')
            .find((b) => b.text().startsWith('A-1'))!
            .trigger('click');

        expect(wrapper.emitted('place')).toEqual([['a1']]);
        expect(seen.at(-1)).toEqual({ place: 'a1', state: 'free' });
        expect(wrapper.get('[data-test="place-details"]').text()).toContain(
            'Assign here',
        );
    });
});

describe('the seat overlay (F3d, D-RES-05)', () => {
    const seated = viewData({
        occupancy: {
            places: {
                a1: {
                    state: 'booked',
                    holderType: 'registration',
                    registrationId: 'r1',
                    bookingId: 'b1',
                    holderName: 'Anna',
                    holderUsername: null,
                    registrationUrl: null,
                    competitionEntries: [
                        {
                            competitionId: 'c1',
                            competitionName: 'CS2 Cup',
                            teamName: 'Rot',
                            status: 'checked_in',
                        },
                    ],
                    seatRow: null,
                },
            },
        },
    });

    it("writes the chosen overlay on the seats and remembers it with this surface's view", async () => {
        vi.useFakeTimers();
        const wrapper = mountView({ view: seated, list: true });

        expect(wrapper.findAll('[data-seat-label]')).toHaveLength(0);

        await wrapper.get('[data-test="seat-overlay"]').setValue('team');

        expect(wrapper.get('[data-seat-label="a1"]').text()).toBe('Rot');
        expect(wrapper.get('[data-test="overlay-legend"]').text()).toContain(
            'Seats show: Team',
        );

        vi.advanceTimersByTime(1000);

        expect(
            localStorage.getItem(memoryKey('event-1', 'admission-desk')),
        ).toBe('plan=plan-1&overlay=team');
        // The host page's address bar is not the embedding's to write.
        expect(window.location.search).toBe('?search=anna');
    });
});
