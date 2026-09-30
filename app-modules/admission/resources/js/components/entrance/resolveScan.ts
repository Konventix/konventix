/**
 * The console Check-in tab's lookup (#328, spec §4.1): what to do with
 * whatever the scan field received. A KVX1 code is verified by the server for
 * this event; anything else — a ticket reference typed by a guest, a name — is
 * just a search. The server decides admission; this only asks.
 *
 * `fetch` and `cookie` are injectable so vitest, which runs in `node` without
 * a DOM, can prove the request shape. The URL is always the Wayfinder route
 * the page hands in, never a value a scan could steer.
 */
export type ResolveOutcome =
    | { kind: 'admission'; admissionId: string; reference: string }
    | { kind: 'refused'; reason: string; message: string }
    | { kind: 'search'; query: string }
    | { kind: 'oversized' }
    | { kind: 'error' };

const TOKEN_PREFIX = 'KVX1.';

/** What the server's `token` rule accepts; longer is refused before the request. */
export const MAX_CODE_LENGTH = 2048;

export function looksLikeToken(code: string): boolean {
    return code.trim().startsWith(TOKEN_PREFIX);
}

function xsrfToken(cookie: string): string | undefined {
    const raw = cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.slice('XSRF-TOKEN='.length);

    return raw === undefined ? undefined : decodeURIComponent(raw);
}

export async function resolveScan(
    url: string,
    raw: string,
    options: { fetch?: typeof fetch; cookie?: string } = {},
): Promise<ResolveOutcome> {
    const code = raw.trim();

    if (!looksLikeToken(code)) {
        return { kind: 'search', query: code };
    }

    if (code.length > MAX_CODE_LENGTH) {
        return { kind: 'oversized' };
    }

    const request = options.fetch ?? fetch;
    const xsrf = xsrfToken(
        options.cookie ??
            (typeof document === 'undefined' ? '' : document.cookie),
    );

    try {
        const response = await request(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(xsrf === undefined ? {} : { 'X-XSRF-TOKEN': xsrf }),
            },
            body: JSON.stringify({ token: code }),
        });
        const body = (await response.json()) as Record<string, unknown>;

        if (
            response.ok &&
            typeof body.admission_id === 'string' &&
            typeof body.reference === 'string'
        ) {
            return {
                kind: 'admission',
                admissionId: body.admission_id,
                reference: body.reference,
            };
        }

        if (
            response.status === 422 &&
            typeof body.reason === 'string' &&
            typeof body.message === 'string'
        ) {
            return {
                kind: 'refused',
                reason: body.reason,
                message: body.message,
            };
        }
    } catch {
        // Fall through: an unreachable server is an error to show, not to throw.
    }

    return { kind: 'error' };
}
