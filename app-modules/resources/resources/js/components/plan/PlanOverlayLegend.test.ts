// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PlanOverlayLegend from './PlanOverlayLegend.vue';

/**
 * F3d (D-RES-05): beside the plan and on the printed sheet, what the words on
 * the seats are — nothing while the overlay is off, every status with its
 * marker for the status overlay.
 */
function mountLegend(overlay: string) {
    return mount(PlanOverlayLegend, {
        props: { overlay: overlay as 'none' },
        global: {
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    Object.entries(replace ?? {}).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });
}

describe('PlanOverlayLegend', () => {
    it('says nothing while the overlay is off', () => {
        expect(mountLegend('none').html()).toBe('<!--v-if-->');
    });

    it('names the overlay, and for the name nothing more', () => {
        const legend = mountLegend('name');

        expect(legend.text()).toBe('Seats show: Name');
        expect(legend.findAll('li')).toHaveLength(0);
    });

    it('lists every status with a marker, filled while in play, a ring once over', () => {
        const legend = mountLegend('status');
        const items = legend.findAll('li[data-status]');

        expect(items.map((item) => item.attributes('data-status'))).toEqual([
            'playing',
            'checked_in',
            'entered',
            'incomplete',
            'finished',
            'disqualified',
            'withdrawn',
            'cancelled',
        ]);
        expect(items[0].get('circle').attributes('fill')).toBe('var(--accent)');
        expect(items[4].get('circle').attributes('fill')).toBe(
            'var(--surface)',
        );
        expect(legend.text()).toContain(
            'An occupied seat without a label: not in a tournament of this event.',
        );
    });
});
