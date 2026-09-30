import { describe, expect, it, vi } from 'vitest';
import { looksLikeToken, MAX_CODE_LENGTH, resolveScan } from './resolveScan';

const URL = '/admin/events/01j0/entrance/check-in/resolve';

function answering(status: number, body: unknown) {
    return vi.fn(
        async () =>
            new Response(JSON.stringify(body), {
                status,
                headers: { 'Content-Type': 'application/json' },
            }),
    );
}

describe('looksLikeToken', () => {
    it('recognises a KVX1 code, with surrounding whitespace from a wedge scanner', () => {
        expect(looksLikeToken('KVX1.kid.body.sig')).toBe(true);
        expect(looksLikeToken('  KVX1.kid.body.sig\n')).toBe(true);
    });

    it('does not take a ticket reference or a name for a code', () => {
        expect(looksLikeToken('AB12-CD34')).toBe(false);
        expect(looksLikeToken('erika')).toBe(false);
    });
});

describe('resolveScan', () => {
    it('treats anything that is not a code as a search and asks the server nothing', async () => {
        const fetch = answering(200, {});

        await expect(
            resolveScan(URL, ' ab12-cd34 ', { fetch }),
        ).resolves.toEqual({ kind: 'search', query: 'ab12-cd34' });
        expect(fetch).not.toHaveBeenCalled();
    });

    it('posts the trimmed code as JSON with the XSRF header and returns the admission', async () => {
        const fetch = answering(200, {
            admission_id: '01jadm',
            reference: 'AB12-CD34',
        });

        const outcome = await resolveScan(URL, 'KVX1.kid.body.sig\n', {
            fetch,
            cookie: 'a=b; XSRF-TOKEN=tok%3D%3D; c=d',
        });

        expect(outcome).toEqual({
            kind: 'admission',
            admissionId: '01jadm',
            reference: 'AB12-CD34',
        });
        const [url, init] = fetch.mock.calls[0] as unknown as [
            string,
            RequestInit,
        ];
        expect(url).toBe(URL);
        expect(init.method).toBe('POST');
        expect(init.credentials).toBe('same-origin');
        expect(init.body).toBe(JSON.stringify({ token: 'KVX1.kid.body.sig' }));
        expect(init.headers).toMatchObject({
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': 'tok==',
        });
    });

    it("returns the server's reason and sentence for a refused code", async () => {
        const fetch = answering(422, {
            reason: 'wrong_event',
            message: 'This ticket belongs to a different event.',
        });

        await expect(
            resolveScan(URL, 'KVX1.a.b.c', { fetch }),
        ).resolves.toEqual({
            kind: 'refused',
            reason: 'wrong_event',
            message: 'This ticket belongs to a different event.',
        });
    });

    it('is an error for a validation-shaped 422, another status or a network failure', async () => {
        await expect(
            resolveScan(URL, 'KVX1.a.b.c', {
                fetch: answering(422, { errors: { token: ['required'] } }),
            }),
        ).resolves.toEqual({ kind: 'error' });
        await expect(
            resolveScan(URL, 'KVX1.a.b.c', { fetch: answering(500, {}) }),
        ).resolves.toEqual({ kind: 'error' });
        await expect(
            resolveScan(URL, 'KVX1.a.b.c', {
                fetch: vi.fn(async () => {
                    throw new TypeError('offline');
                }),
            }),
        ).resolves.toEqual({ kind: 'error' });
    });

    it('refuses a code longer than the server accepts without sending it', async () => {
        const fetch = answering(200, {});
        const long = `KVX1.${'a'.repeat(MAX_CODE_LENGTH)}`;
        const atLimit = `KVX1.${'a'.repeat(MAX_CODE_LENGTH - 5)}`;

        // Derivation: 'KVX1.' is 5 characters, so the first is 2053 long and the second exactly 2048.
        await expect(resolveScan(URL, long, { fetch })).resolves.toEqual({
            kind: 'oversized',
        });
        expect(fetch).not.toHaveBeenCalled();

        await resolveScan(URL, atLimit, { fetch });
        expect(fetch).toHaveBeenCalledTimes(1);
    });
});
