// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import SeatLocatorPanel from './SeatLocatorPanel.vue';

/**
 * F3c (D-RES-04): the seat locator the admission and competition check-in
 * desks carry in their slots. It says in words where the guest or the team
 * sits (or that nobody seated them), rings the places on the plan, and — the
 * point of the slot — shows nothing and no error to a desk account that may
 * not look at the hall.
 */
vi.mock('@/routes/admin/events/seating', () => ({
    seats: (event: string, options: { query: Record<string, string[]> }) => ({
        url: `/admin/events/${event}/seating/seats?${Object.entries(
            options.query,
        )
            .flatMap(([key, ids]) => ids.map((id) => `${key}[]=${id}`))
            .join('&')}`,
    }),
    planData: (event: string) => ({
        url: `/admin/events/${event}/seating/plan-data`,
    }),
}));

type Located = Konventix.Resources.Data.LocatedSeatData;

const embeds: Record<string, unknown>[] = [];
const EventPlanEmbed = defineComponent({
    props: {
        eventId: String,
        surface: String,
        highlightedPlaceIds: Array,
        poll: Boolean,
        compact: Boolean,
    },
    setup(props) {
        embeds.push(props as Record<string, unknown>);

        return () => h('div', { 'data-test': 'embed' });
    },
});

const place = (id: string, ref: string, zone: string | null = 'North') => ({
    id,
    planId: 'plan-1',
    ref,
    zone,
    category: 'Standard',
});

function located(
    subjectId: string,
    places: ReturnType<typeof place>[],
    fromRegistration = false,
    row: Located['row'] = null,
): Located {
    return { subjectId, fromRegistration, places, row };
}

let requests: string[] = [];
let answer: () => Promise<Response>;

function json(body: unknown, status = 200): Promise<Response> {
    return Promise.resolve(
        new Response(JSON.stringify(body), {
            status,
            headers: { 'Content-Type': 'application/json' },
        }),
    );
}

beforeEach(() => {
    requests = [];
    embeds.length = 0;
    answer = () => json({ admissions: [], users: [] });
    vi.stubGlobal(
        'fetch',
        vi.fn((url: string, init: RequestInit) => {
            requests.push(url);
            expect((init.headers as Record<string, string>).Accept).toBe(
                'application/json',
            );

            return answer();
        }),
    );
});

afterEach(() => {
    vi.unstubAllGlobals();
});

function mountPanel(props: Record<string, unknown> = {}) {
    return mount(SeatLocatorPanel, {
        props: {
            eventId: 'ev1',
            kind: 'admission',
            surface: 'admission-desk',
            available: true,
            subjectIds: ['t1'],
            subjectNames: { t1: 'Anna Beispiel' },
            ...props,
        },
        global: {
            mocks: {
                $t: (key: string, replace: Record<string, string> = {}) =>
                    Object.entries(replace).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
            stubs: { EventPlanEmbed },
        },
    });
}

describe('SeatLocatorPanel', () => {
    it('says where the guest sits and rings the place on the plan', async () => {
        answer = () =>
            json({
                admissions: [located('t1', [place('p10', 'A-10')])],
                users: [],
            });

        const wrapper = mountPanel();
        await flushPromises();

        expect(requests).toEqual([
            '/admin/events/ev1/seating/seats?admissions[]=t1',
        ]);
        expect(wrapper.get('[data-test="seat-locator-entry"]').text()).toBe(
            'Anna Beispiel: A-10 · North · Standard',
        );
        expect(wrapper.get('h2').text()).toBe('Seat on the plan');
        // The plan is told which places to ring and is left to look once.
        expect(embeds.at(-1)).toMatchObject({
            eventId: 'ev1',
            surface: 'admission-desk',
            highlightedPlaceIds: ['p10'],
            poll: false,
            compact: true,
        });
    });

    it('says so when the guest has no seat, and draws no plan for it', async () => {
        answer = () => json({ admissions: [located('t1', [])], users: [] });

        const wrapper = mountPanel();
        await flushPromises();

        expect(wrapper.get('[data-test="seat-locator-entry"]').text()).toBe(
            'Anna Beispiel: No seat assigned',
        );
        expect(wrapper.find('[data-test="embed"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="seat-locator-toggle"]').exists()).toBe(
            false,
        );
    });

    it('says "Reihe 3, place A-04" for a seat picked in a row ticket\'s row, and rings the seat', async () => {
        answer = () =>
            json({
                admissions: [
                    located('t1', [place('p4', 'A-04')], false, {
                        id: 'row-3',
                        label: 'Reihe 3',
                        placeIds: ['p4', 'p5', 'p6'],
                    }),
                ],
                users: [],
            });

        const wrapper = mountPanel();
        await flushPromises();

        expect(wrapper.get('[data-test="seat-locator-entry"]').text()).toBe(
            'Anna Beispiel: Reihe 3, place A-04 · North · Standard',
        );
        expect(embeds.at(-1)).toMatchObject({ highlightedPlaceIds: ['p4'] });
    });

    it('says the row alone, and rings the whole row, for a holder who has not picked', async () => {
        answer = () =>
            json({
                admissions: [
                    located('t1', [], false, {
                        id: 'row-3',
                        label: 'Reihe 3',
                        placeIds: ['p4', 'p5', 'p6'],
                    }),
                ],
                users: [],
            });

        const wrapper = mountPanel();
        await flushPromises();

        expect(wrapper.get('[data-test="seat-locator-entry"]').text()).toBe(
            'Anna Beispiel: Reihe 3 – place not chosen yet',
        );
        expect(wrapper.text()).not.toContain('No seat assigned');
        expect(embeds.at(-1)).toMatchObject({
            highlightedPlaceIds: ['p4', 'p5', 'p6'],
        });
    });

    it("says when the places are the registration's and not the ticket's", async () => {
        answer = () =>
            json({
                admissions: [located('t1', [place('p1', 'A-01')], true)],
                users: [],
            });

        const wrapper = mountPanel();
        await flushPromises();

        expect(wrapper.text()).toContain(
            'These places belong to the ticket’s registration and are not tied to this ticket.',
        );
    });

    it('asks for the people of a team and names every member, seated or not', async () => {
        answer = () =>
            json({
                admissions: [],
                users: [
                    located('u1', [place('p1', 'B-01', null)]),
                    located('u2', []),
                    located('u3', [place('p2', 'B-02'), place('p3', 'B-03')]),
                ],
            });

        const wrapper = mountPanel({
            kind: 'user',
            surface: 'competition-desk',
            subjectIds: ['u1', 'u2', 'u3'],
            subjectNames: { u1: 'Ana', u2: 'Ben', u3: 'Cem' },
            heading: 'Seats of Team Rocket',
        });
        await flushPromises();

        expect(requests).toEqual([
            '/admin/events/ev1/seating/seats?users[]=u1&users[]=u2&users[]=u3',
        ]);
        expect(wrapper.get('h2').text()).toBe('Seats of Team Rocket');
        expect(
            wrapper
                .findAll('[data-test="seat-locator-entry"]')
                .map((entry) => entry.text()),
        ).toEqual([
            'Ana: B-01 · Standard',
            'Ben: No seat assigned',
            'Cem: B-02 · North · Standard; B-03 · North · Standard',
        ]);
        expect(embeds.at(-1)?.highlightedPlaceIds).toEqual(['p1', 'p2', 'p3']);
    });

    it('shows nothing and asks for nothing without view-resources (available is false)', async () => {
        const wrapper = mountPanel({ available: false });
        await flushPromises();

        expect(requests).toEqual([]);
        expect(wrapper.find('[data-test="seat-locator"]').exists()).toBe(false);
    });

    it('shows nothing and asks for nothing before something is selected', async () => {
        const wrapper = mountPanel({ subjectIds: [] });
        await flushPromises();

        expect(requests).toEqual([]);
        expect(wrapper.find('[data-test="seat-locator"]').exists()).toBe(false);
    });

    it('shows nothing, and no error, when the server answers 403', async () => {
        answer = () => json({ message: 'Forbidden' }, 403);

        const wrapper = mountPanel();
        await flushPromises();

        expect(wrapper.find('[data-test="seat-locator"]').exists()).toBe(false);
        expect(wrapper.find('[role="alert"]').exists()).toBe(false);
        expect(wrapper.text()).toBe('');
    });

    it('says quietly that the seat could not be looked up when the server fails', async () => {
        answer = () => json({}, 500);

        const wrapper = mountPanel();
        await flushPromises();

        expect(wrapper.get('[data-test="seat-locator-failed"]').text()).toBe(
            'The seat could not be looked up.',
        );
        expect(wrapper.find('[data-test="embed"]').exists()).toBe(false);
    });

    it('asks again for the next guest and drops the answer of a guest the desk has left', async () => {
        const slow: Array<(response: Response) => void> = [];
        answer = () =>
            new Promise<Response>((resolve) => {
                slow.push(resolve);
            });

        const wrapper = mountPanel();
        await flushPromises();
        await wrapper.setProps({
            subjectIds: ['t2'],
            subjectNames: { t2: 'Ben Beispiel' },
        });
        await flushPromises();

        expect(requests).toEqual([
            '/admin/events/ev1/seating/seats?admissions[]=t1',
            '/admin/events/ev1/seating/seats?admissions[]=t2',
        ]);

        // The first answer comes last: it must not overwrite the second guest.
        slow[1](
            new Response(
                JSON.stringify({
                    admissions: [located('t2', [place('p2', 'A-02')])],
                    users: [],
                }),
            ),
        );
        await flushPromises();
        slow[0](
            new Response(
                JSON.stringify({
                    admissions: [located('t1', [place('p1', 'A-01')])],
                    users: [],
                }),
            ),
        );
        await flushPromises();

        expect(wrapper.text()).toContain('Ben Beispiel: A-02');
        expect(wrapper.text()).not.toContain('A-01');
    });

    it('folds the plan away and back, naming the state, and keeps the words', async () => {
        answer = () =>
            json({
                admissions: [located('t1', [place('p10', 'A-10')])],
                users: [],
            });

        const wrapper = mountPanel();
        await flushPromises();
        const toggle = wrapper.get('[data-test="seat-locator-toggle"]');

        expect(toggle.attributes('aria-expanded')).toBe('true');
        expect(toggle.text()).toBe('Hide the plan');

        await toggle.trigger('click');

        expect(toggle.attributes('aria-expanded')).toBe('false');
        expect(toggle.text()).toBe('Show the plan');
        expect(
            wrapper
                .get(`#${toggle.attributes('aria-controls')}`)
                .attributes('style'),
        ).toContain('display: none');
        expect(wrapper.text()).toContain('A-10 · North · Standard');
    });
});
