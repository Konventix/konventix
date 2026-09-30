import { describe, expect, it } from 'vitest';
import { createGeneration } from './generation';

describe('createGeneration', () => {
    it('is current until bumped, and a captured value stays stale afterwards', () => {
        const generation = createGeneration();
        const captured = generation.current();

        expect(generation.isCurrent(captured)).toBe(true);

        generation.bump();

        expect(generation.isCurrent(captured)).toBe(false);
        expect(generation.isCurrent(generation.current())).toBe(true);
    });
});
