import { trans } from 'laravel-vue-i18n';

export type JsonAnswer<T> =
    | { ok: true; status: number; data: T }
    | {
          ok: false;
          status: number;
          message: string;
          errors: Record<string, string>;
      };

/** Same-origin JSON for the interactions endpoints (ADR-0076). */
export async function sendJson<T>(
    url: string,
    method: 'get' | 'post' | 'delete',
    body?: Record<string, unknown>,
): Promise<JsonAnswer<T>> {
    const xsrf = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.split('=')[1];

    try {
        // gitlab-advanced-sast-exclude — a fixed same-origin Wayfinder route.
        const response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(body ? { 'Content-Type': 'application/json' } : {}),
                ...(method !== 'get' && xsrf
                    ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) }
                    : {}),
            },
            ...(body ? { body: JSON.stringify(body) } : {}),
        });

        if (response.ok) {
            return {
                ok: true,
                status: response.status,
                data: (response.status === 204
                    ? null
                    : await response.json()) as T,
            };
        }

        const payload = (await response.json().catch(() => null)) as {
            message?: string;
            errors?: Record<string, string[]>;
        } | null;
        const errors = Object.fromEntries(
            Object.entries(payload?.errors ?? {}).map(([field, messages]) => [
                field,
                messages[0] ?? '',
            ]),
        );
        const message =
            response.status === 429
                ? trans('Too many attempts. Wait a moment and try again.')
                : (Object.values(errors)[0] ??
                  payload?.message ??
                  trans('That did not work. Try again.'));

        return { ok: false, status: response.status, message, errors };
    } catch {
        return {
            ok: false,
            status: 0,
            message: trans('No connection. Try again.'),
            errors: {},
        };
    }
}
