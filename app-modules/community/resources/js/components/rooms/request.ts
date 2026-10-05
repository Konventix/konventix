/** The request shape every room call shares — the bell's `requestInit()`. */
export function roomRequest(
    method: 'get' | 'post' | 'delete',
    body?: Record<string, unknown>,
    keepalive = false,
): RequestInit {
    const xsrf = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.split('=')[1];

    return {
        method,
        keepalive,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(body ? { 'Content-Type': 'application/json' } : {}),
            ...(method !== 'get' && xsrf
                ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) }
                : {}),
        },
        credentials: 'same-origin',
        ...(body ? { body: JSON.stringify(body) } : {}),
    };
}

export function withQuery(url: string, query: Record<string, string>): string {
    const target = new URL(url, window.location.origin);

    for (const [key, value] of Object.entries(query)) {
        target.searchParams.set(key, value);
    }

    return target.toString();
}
