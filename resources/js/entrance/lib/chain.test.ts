import { describe, expect, it } from 'vitest';
import { createChain } from './chain';

describe('createChain', () => {
    it('never overlaps tasks and keeps their order', async () => {
        const chain = createChain();
        const log: string[] = [];
        let running = 0;
        const task = (name: string) => async () => {
            running += 1;
            expect(running).toBe(1);
            log.push(`start ${name}`);
            await new Promise((resolve) => setTimeout(resolve, 5));
            log.push(`end ${name}`);
            running -= 1;
        };

        await Promise.all([chain(task('a')), chain(task('b'))]);

        expect(log).toEqual(['start a', 'end a', 'start b', 'end b']);
    });

    it('runs the next task after one failed', async () => {
        const chain = createChain();
        const first = chain(async () => {
            throw new Error('boom');
        });
        const second = chain(async () => undefined);

        await expect(first).rejects.toThrow('boom');
        await expect(second).resolves.toBeUndefined();
    });
});
