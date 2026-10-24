// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import { PROFILE_LINKS_CHUNK, usePublicSeatplan } from './usePublicSeatplan';

/**
 * What the public seat plan's fetches do when they are asked for profile links
 * (D-RES-18, D-RES-19): chunks the endpoint accepts, one after the other, once per
 * handle per occupancy, never for a guest, and what a failure frees. The
 * network is stubbed; the block's own use of this is covered through the block
 * (`PublicSeatplanBlockCard.test.ts`).
 */
const urls = {
    plan: '/seatplans/e1/plan-1',
    occupancy: '/seatplans/e1/plan-1/occupancy',
    mine: '/my/seatplans/e1/plan-1',
    profileLinks: '/my/seatplans/e1/plan-1/profile-links',
};

type Reply = { status: number; body?: unknown } | Error;

let calls: string[] = [];
let replies: Record<string, (url: string) => Reply | Promise<Reply>>;
let mounted: ReturnType<typeof mount>[] = [];

const handlesOf = (url: string): string[] => [
    ...new URLSearchParams(url.split('?')[1]).getAll('handles[]'),
];
const profileCalls = (): string[] =>
    calls.filter((url) => url.startsWith(urls.profileLinks));
const names = (count: number, from = 0): string[] =>
    Array.from({ length: count }, (_, i) => `user${from + i}`);
const linksFor = (handles: string[]): Record<string, string> =>
    Object.fromEntries(handles.map((handle) => [handle, `/u/${handle}`]));

beforeEach(() => {
    calls = [];
    replies = {
        [urls.plan]: () => ({
            status: 200,
            body: { eventId: 'e1', plan: {}, categories: [] },
        }),
        [urls.occupancy]: () => ({
            status: 200,
            body: { eventId: 'e1', planId: 'plan-1', places: {} },
        }),
        [urls.mine]: () => ({
            status: 200,
            body: { placeIds: [], pickerUrl: null },
        }),
        [urls.profileLinks]: (url) => ({
            status: 200,
            body: { links: linksFor(handlesOf(url)) },
        }),
    };
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string) => {
            calls.push(url);
            const reply = await (replies[url.split('?')[0]]?.(url) ?? {
                status: 404,
            });

            if (reply instanceof Error) {
                throw reply;
            }

            return {
                ok: reply.status >= 200 && reply.status < 300,
                status: reply.status,
                json: async () => reply.body,
            } as Response;
        }),
    );
});

afterEach(() => {
    mounted.forEach((wrapper) => wrapper.unmount());
    mounted = [];
    vi.unstubAllGlobals();
});

async function seatplan(
    options: { signedIn?: boolean; profileLinks?: string | null } = {},
) {
    let api!: ReturnType<typeof usePublicSeatplan>;

    mounted.push(
        mount(
            defineComponent({
                setup() {
                    api = usePublicSeatplan(
                        () => ({
                            ...urls,
                            profileLinks:
                                options.profileLinks === undefined
                                    ? urls.profileLinks
                                    : options.profileLinks,
                        }),
                        () => options.signedIn ?? true,
                    );

                    return () => null;
                },
            }),
        ),
    );
    await flushPromises();

    return api;
}

describe('requestProfileLinks: chunks of what the endpoint takes (D-RES-19)', () => {
    it('is the endpoint’s own limit', () => {
        expect(PROFILE_LINKS_CHUNK).toBe(25);
    });

    it('asks a short list in one call and keeps the answers', async () => {
        const api = await seatplan();

        await api.requestProfileLinks(['berta', 'carl']);

        expect(profileCalls()).toEqual([
            `${urls.profileLinks}?handles[]=berta&handles[]=carl`,
        ]);
        expect(api.profileLinks.value).toEqual({
            berta: '/u/berta',
            carl: '/u/carl',
        });
    });

    it('splits a long list into calls of at most 25, in order, one after the other', async () => {
        const api = await seatplan();
        const all = names(60);
        let running = 0;
        let overlap = 0;
        replies[urls.profileLinks] = async (url) => {
            running += 1;
            overlap = Math.max(overlap, running);
            await Promise.resolve();
            running -= 1;

            return { status: 200, body: { links: linksFor(handlesOf(url)) } };
        };

        await api.requestProfileLinks(all);

        expect(profileCalls().map((url) => handlesOf(url).length)).toEqual([
            25, 25, 10,
        ]);
        expect(profileCalls().flatMap(handlesOf)).toEqual(all);
        expect(overlap).toBe(1);
        expect(Object.keys(api.profileLinks.value)).toEqual(all);
    });

    it('shows the first chunk’s links before the rest have arrived', async () => {
        const api = await seatplan();
        const all = names(30);
        let release!: () => void;
        const gate = new Promise<void>((resolve) => {
            release = resolve;
        });
        replies[urls.profileLinks] = async (url) => {
            if (handlesOf(url)[0] === 'user25') {
                await gate;
            }

            return { status: 200, body: { links: linksFor(handlesOf(url)) } };
        };

        const asking = api.requestProfileLinks(all);
        await flushPromises();

        expect(Object.keys(api.profileLinks.value)).toEqual(names(25));

        release();
        await asking;

        expect(Object.keys(api.profileLinks.value)).toEqual(all);
    });

    it('asks once per handle: a repeat, a duplicate and an empty handle ask nothing', async () => {
        const api = await seatplan();

        await api.requestProfileLinks(['berta', 'berta', '']);
        await api.requestProfileLinks(['berta']);
        await api.requestProfileLinks([]);

        expect(profileCalls()).toHaveLength(1);

        await api.requestProfileLinks(['berta', 'carl']);

        expect(profileCalls().map(handlesOf)).toEqual([['berta'], ['carl']]);
    });

    it('stops at the first refusal and frees the handles it got no answer for, the answered ones stay', async () => {
        const api = await seatplan();
        const all = names(60);
        let failing = true;
        replies[urls.profileLinks] = (url) =>
            failing && handlesOf(url)[0] === 'user25'
                ? { status: 429 }
                : {
                      status: 200,
                      body: { links: linksFor(handlesOf(url)) },
                  };

        await api.requestProfileLinks(all);

        // The third chunk is never tried after a 429.
        expect(profileCalls().map((url) => handlesOf(url)[0])).toEqual([
            'user0',
            'user25',
        ]);
        expect(Object.keys(api.profileLinks.value)).toEqual(names(25));

        failing = false;
        await api.requestProfileLinks(all);

        // The first chunk is known; the freed ones are asked for again, in chunks.
        expect(profileCalls().slice(2).flatMap(handlesOf)).toEqual(
            names(35, 25),
        );
        expect(Object.keys(api.profileLinks.value)).toEqual(all);
    });

    it('treats a network failure like a refusal', async () => {
        const api = await seatplan();
        replies[urls.profileLinks] = () => new Error('offline');

        await api.requestProfileLinks(['berta']);

        expect(api.profileLinks.value).toEqual({});

        replies[urls.profileLinks] = (url) => ({
            status: 200,
            body: { links: linksFor(handlesOf(url)) },
        });
        await api.requestProfileLinks(['berta']);

        expect(api.profileLinks.value).toEqual({ berta: '/u/berta' });
    });

    it('asks nothing as a guest, nor without the endpoint’s address', async () => {
        const guest = await seatplan({ signedIn: false });
        await guest.requestProfileLinks(['berta']);

        const cached = await seatplan({ profileLinks: null });
        await cached.requestProfileLinks(['berta']);

        expect(profileCalls()).toEqual([]);
        expect(guest.profileLinks.value).toEqual({});
    });

    it('drops the answers of names that were replaced while it waited, and asks the rest of nobody', async () => {
        const api = await seatplan();
        let release!: () => void;
        const gate = new Promise<void>((resolve) => {
            release = resolve;
        });
        replies[urls.profileLinks] = async (url) => {
            await gate;

            return { status: 200, body: { links: linksFor(handlesOf(url)) } };
        };

        const asking = api.requestProfileLinks(names(30));
        await flushPromises();
        // A refresh replaces the occupancy, hence the names.
        await api.refresh();
        release();
        await asking;

        expect(profileCalls()).toHaveLength(1);
        expect(api.profileLinks.value).toEqual({});

        // The new names are asked for in full: nothing is remembered from the old.
        replies[urls.profileLinks] = (url) => ({
            status: 200,
            body: { links: linksFor(handlesOf(url)) },
        });
        await api.requestProfileLinks(['user0']);

        expect(profileCalls()).toHaveLength(2);
        expect(api.profileLinks.value).toEqual({ user0: '/u/user0' });
    });
});
