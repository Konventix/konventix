import { describe, expect, it, vi } from 'vitest';
import { CAMERA_STORAGE_KEY } from './camera';
import { useCameraPicker } from './useCameraPicker';

function devices(count: number) {
    let list = Array.from({ length: count }, (_, i) => ({
        kind: 'videoinput',
        deviceId: `d${i}`,
        label: `Cam ${i}`,
    }));
    const listeners: Array<() => void> = [];

    return {
        set: (n: number) => {
            list = list.slice(0, n);
            listeners.forEach((each) => each());
        },
        mediaDevices: {
            enumerateDevices: async () => list,
            addEventListener: (_: string, fn: () => void) => listeners.push(fn),
            removeEventListener: vi.fn(),
        },
    };
}

function setup(count: number, storage?: unknown) {
    const d = devices(count);
    const picker = useCameraPicker({
        mediaDevices: d.mediaDevices as never,
        storage: storage as never,
    });

    picker.start();

    return { d, picker };
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('useCameraPicker', () => {
    it('is hidden with one camera and shown with two', async () => {
        const one = setup(1);
        await flush();
        expect(one.picker.available.value).toBe(false);

        const two = setup(2);
        await flush();
        expect(two.picker.available.value).toBe(true);
        expect(two.picker.cameras.value.map((c) => c.deviceId)).toEqual([
            'd0',
            'd1',
        ]);
    });

    it('hides the control again when devicechange leaves one', async () => {
        const s = setup(2);
        await flush();

        s.d.set(1);
        await flush();

        expect(s.picker.available.value).toBe(false);
    });

    it('stores the choice', async () => {
        const storage = {
            getItem: vi.fn(),
            setItem: vi.fn(),
            removeItem: vi.fn(),
        };
        const s = setup(2, storage);

        s.picker.choose('d1');

        expect(storage.setItem).toHaveBeenCalledWith(CAMERA_STORAGE_KEY, 'd1');
    });

    it('does not throw when storage does', () => {
        const storage = {
            getItem: vi.fn(),
            setItem: () => {
                throw new Error('private mode');
            },
            removeItem: vi.fn(),
        };
        const s = setup(2, storage);

        expect(() => s.picker.choose('d1')).not.toThrow();
    });
});
