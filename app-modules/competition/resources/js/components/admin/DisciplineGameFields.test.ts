// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import DisciplineGameFields from './DisciplineGameFields.vue';

/** #773: the map pool belongs to games whose engine controls servers. */
const catalogue = [
    {
        id: 'cs',
        name: 'CS2',
        retired: false,
        engine: 'cs2',
        modes: [{ key: 'wingman', name: 'Wingman', teamSize: 2 }],
    },
    {
        id: 'tt',
        name: 'Table tennis',
        retired: false,
        engine: 'manual',
        modes: [{ key: 'single', name: 'Singles', teamSize: 1 }],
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
    it('shows the map pool for a game that controls servers', () => {
        expect(
            render('cs', 'wingman').find('[data-test="map-pool"]').exists(),
        ).toBe(true);
    });

    it('hides the map pool for a manual game with a mode', () => {
        expect(
            render('tt', 'single').find('[data-test="map-pool"]').exists(),
        ).toBe(false);
    });
});
