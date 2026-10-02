import { trans } from 'laravel-vue-i18n';

type UploadAnswer =
    | { ok: true; data: Konventix.Gallery.Data.GalleryImageRowData }
    | { ok: false; message: string };

/**
 * Posts one image to the gallery's upload route. XMLHttpRequest rather than
 * fetch because only it reports upload progress; the XSRF header comes from
 * the cookie as in `lib/interactions/request.ts`. The server's first
 * validation message is the failure text when it sends one.
 */
export function uploadFile(
    url: string,
    file: File,
    onProgress: (fraction: number) => void,
): Promise<UploadAnswer> {
    return new Promise((resolve) => {
        const request = new XMLHttpRequest();
        const body = new FormData();
        body.append('file', file);

        const xsrf = document.cookie
            .split('; ')
            .find((row) => row.startsWith('XSRF-TOKEN='))
            ?.split('=')[1];

        request.open('POST', url);
        request.withCredentials = true;
        request.setRequestHeader('Accept', 'application/json');
        request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        if (xsrf) {
            request.setRequestHeader('X-XSRF-TOKEN', decodeURIComponent(xsrf));
        }

        request.upload.onprogress = (event) => {
            if (event.lengthComputable && event.total > 0) {
                onProgress(event.loaded / event.total);
            }
        };

        request.onerror = () =>
            resolve({ ok: false, message: trans('No connection. Try again.') });

        request.onload = () => {
            let payload: unknown = null;

            try {
                payload = JSON.parse(request.responseText);
            } catch {
                payload = null;
            }

            if (request.status >= 200 && request.status < 300 && payload) {
                resolve({
                    ok: true,
                    data: payload as Konventix.Gallery.Data.GalleryImageRowData,
                });

                return;
            }

            const body = payload as {
                message?: string;
                errors?: Record<string, string[]>;
            } | null;
            const first = Object.values(body?.errors ?? {})[0]?.[0];

            resolve({
                ok: false,
                message:
                    request.status === 413
                        ? trans('This file is larger than 30 MB.')
                        : (first ??
                          body?.message ??
                          trans('That did not work. Try again.')),
            });
        };

        request.send(body);
    });
}
