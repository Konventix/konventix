import { describe, expect, it } from 'vitest';
import type { UploadItem } from './uploadQueue';
import {
    MAX_BYTES,
    enqueue,
    nextToStart,
    precheck,
    retried,
    summarize,
} from './uploadQueue';

const jpeg = (name = 'a.jpg', size = 1000) => ({
    name,
    size,
    type: 'image/jpeg',
});

describe('precheck', () => {
    it('accepts JPEG, PNG and WebP up to 30 MB', () => {
        expect(precheck(jpeg())).toBeNull();
        expect(
            precheck({ name: 'b.png', size: MAX_BYTES, type: 'image/png' }),
        ).toBeNull();
        expect(
            precheck({ name: 'c.webp', size: 1, type: 'image/webp' }),
        ).toBeNull();
    });

    it('refuses HEIC by name or type, other types and anything larger', () => {
        expect(precheck({ name: 'IMG_1.HEIC', size: 1, type: '' })).toContain(
            'HEIC',
        );
        expect(
            precheck({ name: 'x.jpg', size: 1, type: 'image/heif' }),
        ).toContain('HEIC');
        expect(
            precheck({ name: 'x.gif', size: 1, type: 'image/gif' }),
        ).not.toBeNull();
        expect(precheck(jpeg('big.jpg', MAX_BYTES + 1))).not.toBeNull();
    });
});

describe('queue', () => {
    let counter = 0;
    const key = () => `k${++counter}`;

    it('queues accepted files and marks refused ones without uploading them', () => {
        const items = enqueue(
            [],
            [jpeg('a.jpg'), { name: 'b.heic', size: 1, type: 'image/heic' }],
            key,
        );

        expect(items.map((item) => item.status)).toEqual(['queued', 'refused']);
        expect(items[1].error).toContain('HEIC');
    });

    it('starts at most three at a time, oldest first', () => {
        const items: UploadItem[] = enqueue(
            [],
            [jpeg('1'), jpeg('2'), jpeg('3'), jpeg('4'), jpeg('5')],
            key,
        );
        items[0] = { ...items[0], status: 'uploading' };

        expect(nextToStart(items)).toEqual([items[1].key, items[2].key]);
    });

    it('puts a failed upload back in the queue on retry', () => {
        const items = enqueue([], [jpeg()], key).map((item) => ({
            ...item,
            status: 'failed' as const,
            error: 'boom',
            progress: 0.4,
        }));

        expect(retried(items, items[0].key)[0]).toMatchObject({
            status: 'queued',
            error: null,
            progress: 0,
        });
    });
});

describe('summarize', () => {
    it('counts active, done and failed or refused items', () => {
        const base = enqueue([], [jpeg('1'), jpeg('2'), jpeg('3')], () => 'x');
        const items: UploadItem[] = [
            { ...base[0], status: 'done' },
            { ...base[1], status: 'failed' },
            { ...base[2], status: 'uploading' },
        ];

        expect(summarize(items)).toEqual({ active: 1, done: 1, failed: 1 });
    });
});
