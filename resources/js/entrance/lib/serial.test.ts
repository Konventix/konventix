import { describe, expect, it } from 'vitest';
import { createSerial } from './serial';

function gate(): { promise: Promise<void>; open: () => void } {
    let open!: () => void;
    const promise = new Promise<void>((resolve) => (open = resolve));

    return { promise, open };
}

describe('createSerial', () => {
    it('never overlaps runs and coalesces calls made meanwhile into one rerun', async () => {
        let active = 0;
        let maxActive = 0;
        const seen: number[] = [];
        const gates = [gate(), gate()];
        const serial = createSerial(async (n: number) => {
            seen.push(n);
            active += 1;
            maxActive = Math.max(maxActive, active);
            await gates[seen.length - 1].promise;
            active -= 1;
        });

        const first = serial(1);
        const second = serial(2); // during run 1
        const third = serial(3); // also during run 1: same single rerun
        gates[0].open();
        await Promise.resolve();
        await Promise.resolve();
        gates[1].open();
        await Promise.all([first, second, third]);

        expect(seen).toEqual([1, 3]); // the rerun carries the latest argument
        expect(maxActive).toBe(1);
    });

    it('starts fresh after a run finished', async () => {
        const seen: number[] = [];
        const serial = createSerial(async (n: number) => void seen.push(n));

        await serial(1);
        await serial(2);

        expect(seen).toEqual([1, 2]);
    });

    it('passes a rejection to the waiters and recovers afterwards', async () => {
        let fail = true;
        const serial = createSerial(async () => {
            if (fail) {
                throw new Error('rejected');
            }
        });

        await expect(serial(0)).rejects.toThrow('rejected');
        fail = false;
        await expect(serial(0)).resolves.toBeUndefined();
    });
});
