// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { hall } from './__fixtures__/orientationPlan';
import PlanPlacesOutline from './PlanPlacesOutline.vue';

/**
 * The outline around some places (ADR-0090, D-RES-14): the viewer's own row on
 * the public plan. One rectangle around exactly the places named, a word at its
 * top-left that appears once it is legible, upright under a turned view,
 * decorative for assistive technology, design tokens only.
 */
function render(props: Record<string, unknown> = {}) {
    return mount(PlanPlacesOutline, {
        props: {
            document: hall.document,
            placeIds: ['a1', 'a2'],
            label: 'Your row',
            pxPerUnit: 0.1,
            zoom: 4,
            ...props,
        },
    });
}

describe('PlanPlacesOutline', () => {
    it('draws one rectangle around exactly the places named, padded', () => {
        const rect = render().get('rect');

        // A-1 (1700, 1200) and A-2 (2700, 1200), 800 x 800, padded by 150.
        expect(Number(rect.attributes('x'))).toBe(1550);
        expect(Number(rect.attributes('y'))).toBe(1050);
        expect(Number(rect.attributes('width'))).toBe(2100);
        expect(Number(rect.attributes('height'))).toBe(1100);
    });

    it('writes the label as text once it is legible, and keeps the outline when it is not', () => {
        expect(render().get('[data-places-outline-label]').text()).toBe(
            'Your row',
        );

        const far = render({ zoom: 0.1 });

        expect(far.find('[data-places-outline-label]').exists()).toBe(false);
        expect(far.find('rect').exists()).toBe(true);
    });

    it('draws nothing for places the plan does not draw', () => {
        expect(
            render({ placeIds: ['elsewhere'] })
                .find('rect')
                .exists(),
        ).toBe(false);
        expect(
            render({ placeIds: [] }).find('[data-places-outline]').exists(),
        ).toBe(false);
    });

    it('keeps the label upright under a turned view, is decorative and uses tokens only', () => {
        const plain = render();
        const turned = render({ orientation: { quarterTurns: 1 } });

        expect(
            plain
                .get('[data-places-outline-label]')
                .element.parentElement?.getAttribute('transform'),
        ).toBeNull();
        expect(
            turned
                .get('[data-places-outline-label]')
                .element.parentElement?.getAttribute('transform'),
        ).not.toBeNull();
        expect(
            plain.get('[data-places-outline]').attributes('aria-hidden'),
        ).toBe('true');
        expect(plain.get('[data-places-outline]').classes()).toContain(
            'pointer-events-none',
        );
        expect(plain.html()).not.toMatch(/#[0-9a-f]{3,8}\b|rgb\(|hsl\(/i);
    });
});
