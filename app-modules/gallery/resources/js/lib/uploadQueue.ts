/**
 * The bulk upload's bookkeeping (D-GAL-04): which files wait, which run,
 * which failed and may be retried. The browser refuses what the server
 * would refuse anyway (type, HEIC, 30 MB) before spending the bytes; the
 * server's answer stays the authority. Pure for Vitest.
 */
import { trans } from 'laravel-vue-i18n';

export const MAX_BYTES = 30 * 1024 * 1024;
export const CONCURRENCY = 3;

const ACCEPTED = ['image/jpeg', 'image/png', 'image/webp'];

export type UploadStatus =
    'queued' | 'uploading' | 'done' | 'failed' | 'refused';

export type UploadItem = {
    key: string;
    name: string;
    size: number;
    status: UploadStatus;
    progress: number;
    error: string | null;
};

type FileLike = { name: string; size: number; type: string };

export function precheck(file: FileLike): string | null {
    if (
        /\.(heic|heif)$/i.test(file.name) ||
        /^image\/hei[cf]/i.test(file.type)
    ) {
        return trans(
            'HEIC photos cannot be processed yet. Export them as JPEG and upload again.',
        );
    }

    if (!ACCEPTED.includes(file.type)) {
        return trans('Upload a JPEG, PNG or WebP image.');
    }

    if (file.size > MAX_BYTES) {
        return trans('This file is larger than 30 MB.');
    }

    return null;
}

export function enqueue(
    items: UploadItem[],
    files: FileLike[],
    makeKey: () => string,
): UploadItem[] {
    return [
        ...items,
        ...files.map((file): UploadItem => {
            const error = precheck(file);

            return {
                key: makeKey(),
                name: file.name,
                size: file.size,
                status: error === null ? 'queued' : 'refused',
                progress: 0,
                error,
            };
        }),
    ];
}

export function nextToStart(
    items: UploadItem[],
    concurrency = CONCURRENCY,
): string[] {
    const running = items.filter((item) => item.status === 'uploading').length;

    return items
        .filter((item) => item.status === 'queued')
        .slice(0, Math.max(0, concurrency - running))
        .map((item) => item.key);
}

export function retried(items: UploadItem[], key: string): UploadItem[] {
    return items.map((item) =>
        item.key === key && item.status === 'failed'
            ? { ...item, status: 'queued', error: null, progress: 0 }
            : item,
    );
}

/** Counts for the status line: what is still going, what finished, what did not. */
export function summarize(items: UploadItem[]): {
    active: number;
    done: number;
    failed: number;
} {
    return {
        active: items.filter(
            (item) => item.status === 'queued' || item.status === 'uploading',
        ).length,
        done: items.filter((item) => item.status === 'done').length,
        failed: items.filter(
            (item) => item.status === 'failed' || item.status === 'refused',
        ).length,
    };
}
