// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import DisciplineGameFields from './DisciplineGameFields.vue';

/**
 * #773, #780: the map pool belongs to modes whose capabilities ask for
 * one; the engine string decides nothing.
 */
const cs2 = {
    automated: true,
    reportsResults: true,
    maps: 'pool_at_least_best_of',
    sides: 2,
    requiredAccount: 'steam',
    joinScheme: 'steam_connect',
};
const byHand = {
    automated: false,
    reportsResults: false,
    maps: 'none',
    sides: null,
    requiredAccount: null,
    joinScheme: null,
};
const catalogue = [
    {
        id: 'cs',
        name: 'CS2',
        retired: false,
        engine: 'cs2',
        modes: [
            { key: 'wingman', name: 'Wingman', teamSize: 2, capabilities: cs2 },
        ],
    },
    {
        id: 'tt',
        name: 'Table tennis',
        retired: false,
        engine: 'manual',
        modes: [
            {
                key: 'single',
                name: 'Singles',
                teamSize: 1,
                capabilities: byHand,
            },
        ],
    },
    {
        // A future engine Competition has never heard of: its capability
        // still decides.
        id: 'nx',
        name: 'Next',
        retired: false,
        engine: 'next-engine',
        modes: [{ key: 'duel', name: 'Duel', teamSize: 1, capabilities: cs2 }],
    },
] as never;

function render(gameId: string, gameMode: string) {
    return mount(DisciplineGameFields, {
        props: {
            gameId,
            gameMode,
            mapPool: ['de_mirage'],
            catalogue,
            errors: {},
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('DisciplineGameFields', () => {
    it('shows the map pool for a mode that needs one', () => {
        expect(
            render('cs', 'wingman').find('[data-test="map-pool"]').exists(),
        ).toBe(true);
        expect(
            render('nx', 'duel').find('[data-test="map-pool"]').exists(),
        ).toBe(true);
    });

    it('hides the map pool for a mode that asks for no maps', () => {
        expect(
            render('tt', 'single').find('[data-test="map-pool"]').exists(),
        ).toBe(false);
    });
});
