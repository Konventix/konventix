import { describe, expect, it } from 'vitest';
import { createLatestWins } from './latestWins';

describe('latest wins', () => {
    it('accepts the only request', () => {
        const gate = createLatestWins();

        expect(gate.isLatest(gate.begin())).toBe(true);
    });

    it('drops an older response that arrives after a newer request began', () => {
        const gate = createLatestWins();
        const older = gate.begin();
        const newer = gate.begin();

        expect(gate.isLatest(older)).toBe(false);
        expect(gate.isLatest(newer)).toBe(true);
    });

    it('drops the older response even when it resolves last', () => {
        const gate = createLatestWins();
        const applied: number[] = [];
        const older = gate.begin();
        const newer = gate.begin();

        for (const ticket of [newer, older]) {
            if (gate.isLatest(ticket)) {
                applied.push(ticket);
            }
        }

        expect(applied).toEqual([newer]);
    });
});
