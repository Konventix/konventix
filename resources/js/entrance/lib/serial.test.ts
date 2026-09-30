import { describe, expect, it } from 'vitest';
import { createSerial, skipSuperseded } from './serial';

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

describe('skipSuperseded', () => {
    it('skips a rerun queued for a generation that is no longer current', async () => {
        let current = 1;
        const runs: string[] = [];
        const hold = gate();
        const serial = createSerial(
            skipSuperseded(
                (gen) => gen === current,
                async (arg: { gen: number; client: string }) => {
                    runs.push(arg.client);
                    await hold.promise;
                },
            ),
        );

        const first = serial({ gen: 1, client: 'old-token' });
        const rerun = serial({ gen: 1, client: 'old-token' }); // queued as the rerun
        current = 2; // re-paired while the first run is in flight
        hold.open();
        await Promise.all([first, rerun]);

        expect(runs).toEqual(['old-token']); // the rerun never ran
    });

    it('runs a rerun that is still current', async () => {
        const runs: number[] = [];
        const hold = gate();
        const serial = createSerial(
            skipSuperseded(
                () => true,
                async (arg: { gen: number }) => {
                    runs.push(arg.gen);
                    await hold.promise;
                },
            ),
        );

        const a = serial({ gen: 1 });
        const b = serial({ gen: 1 });
        hold.open();
        await Promise.all([a, b]);

        expect(runs).toEqual([1, 1]);
    });
});
