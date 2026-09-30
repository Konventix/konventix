import { afterEach, describe, expect, it, vi } from 'vitest';
import { DeviceRejectedError, EntranceApi, EntranceApiError } from './sync';

function respond(status: number, body: unknown = {}): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
}

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('EntranceApi.search', () => {
    it('asks with the query and the name tag, uncached, and unwraps results', async () => {
        const fetchMock = vi
            .fn()
            .mockResolvedValue(
                respond(200, { results: [{ admissionId: 'A' }] }),
            );
        vi.stubGlobal('fetch', fetchMock);
        const controller = new AbortController();

        const results = await new EntranceApi(
            'https://door.test',
            'tok',
        ).search(
            'ab12 cd34',
            { operator_user_id: '01OP', operator_label: null },
            controller.signal,
        );

        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];

        expect(results).toEqual([{ admissionId: 'A' }]);
        expect(url).toBe(
            'https://door.test/api/entrance/search?q=ab12+cd34&operator_user_id=01OP',
        );
        expect(init.method).toBe('GET');
        expect(init.cache).toBe('no-store');
        // The request owns its own controller (15 s timeout); the caller's signal is chained into it.
        expect(init.signal).toBeInstanceOf(AbortSignal);
        expect(init.signal).not.toBe(controller.signal);
        expect((init.headers as Record<string, string>).Authorization).toBe(
            'Bearer tok',
        );
    });

    it('aborts the request when the caller aborts', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(
                (_url: string, init: RequestInit) =>
                    new Promise((_resolve, reject) => {
                        init.signal?.addEventListener('abort', () =>
                            reject(new DOMException('aborted', 'AbortError')),
                        );
                    }),
            ),
        );
        const controller = new AbortController();

        const pending = new EntranceApi('', 'tok').search(
            'anna',
            {},
            controller.signal,
        );
        controller.abort();

        await expect(pending).rejects.toMatchObject({ name: 'AbortError' });
    });

    it('sends a free-text name tag when there is no user id', async () => {
        const fetchMock = vi
            .fn()
            .mockResolvedValue(respond(200, { results: [] }));
        vi.stubGlobal('fetch', fetchMock);

        await new EntranceApi('', 'tok').search('anna', {
            operator_label: 'Kai (Tür 2)',
        });

        expect(fetchMock.mock.calls[0][0]).toBe(
            '/api/entrance/search?q=anna&operator_label=Kai+%28T%C3%BCr+2%29',
        );
    });

    it('tells a rate limit apart by its status', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(respond(429)));

        await expect(
            new EntranceApi('', 'tok').search('anna', {}),
        ).rejects.toMatchObject({
            constructor: EntranceApiError,
            status: 429,
        });
    });

    it('carries the status of a conflict and of a rejected answer', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(respond(409)));

        await expect(
            new EntranceApi('', 'tok').checkInAdmission('01ADM', 'in', {
                client_scan_id: 's1',
                scanned_at: '2026-10-16T18:00:00.000Z',
                conditions_checked: [],
            }),
        ).rejects.toMatchObject({ constructor: EntranceApiError, status: 409 });
    });

    it('hands fetch an already aborted signal when the caller had aborted', async () => {
        const fetchMock = vi.fn(
            (_url: string, init: RequestInit) =>
                new Promise((_resolve, reject) => {
                    if (init.signal?.aborted) {
                        reject(new DOMException('aborted', 'AbortError'));
                    }
                }),
        );
        vi.stubGlobal('fetch', fetchMock);
        const controller = new AbortController();
        controller.abort();

        await expect(
            new EntranceApi('', 'tok').search('anna', {}, controller.signal),
        ).rejects.toMatchObject({ name: 'AbortError' });
    });

    it('reports a revoked device as such, not as a failed search', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(respond(401)));

        await expect(
            new EntranceApi('', 'tok').search('anna', {}),
        ).rejects.toBeInstanceOf(DeviceRejectedError);
    });
});

describe('EntranceApi.checkInAdmission', () => {
    it('posts the answers and name tag to the direction route and returns the verdict', async () => {
        const verdict = { clientScanId: 's1', result: 'accepted' };
        const fetchMock = vi.fn().mockResolvedValue(respond(200, verdict));
        vi.stubGlobal('fetch', fetchMock);

        const body = {
            client_scan_id: 's1',
            scanned_at: '2026-10-16T18:00:00.000Z',
            operator_user_id: '01OP',
            conditions_checked: [
                { key: 'student', outcome: 'confirmed' as const },
                {
                    key: '01j0wristband',
                    outcome: 'refused' as const,
                    source: 'event' as const,
                },
            ],
        };
        const result = await new EntranceApi('', 'tok').checkInAdmission(
            '01ADM',
            'out',
            body,
        );

        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];

        expect(result).toEqual(verdict);
        expect(url).toBe('/api/entrance/admissions/01ADM/check-out');
        expect(init.method).toBe('POST');
        expect(JSON.parse(init.body as string)).toEqual(body);
    });
});
