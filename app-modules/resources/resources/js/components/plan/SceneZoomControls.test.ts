// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import SceneZoomControls from './SceneZoomControls.vue';

/**
 * The scene's overlay buttons. The zoom trio is what the picker and the
 * editor always had; the rotation trio and its live region exist only for a
 * host that passes `rotatable` (D-RES-02: the organiser's point of view).
 */
const global = { mocks: { $t: (key: string) => key } };

function names(wrapper: ReturnType<typeof mount>): string[] {
    return wrapper
        .findAll('button')
        .map((button) => button.attributes('aria-label') ?? '');
}

describe('SceneZoomControls', () => {
    it('offers only the zoom buttons, and no live region, to a host that is not rotatable', () => {
        const wrapper = mount(SceneZoomControls, { global });

        expect(names(wrapper)).toEqual([
            'Zoom in',
            'Zoom out',
            'Show the whole plan',
        ]);
        expect(wrapper.find('[role="status"]').exists()).toBe(false);
        expect(wrapper.find('[role="group"]').exists()).toBe(false);
    });

    it('adds rotate left, rotate right and reset in a named group when rotatable', () => {
        const wrapper = mount(SceneZoomControls, {
            props: { rotatable: true },
            global,
        });
        const group = wrapper.get('[role="group"]');

        expect(group.attributes('aria-label')).toBe('Rotate the view');
        expect(
            group.findAll('button').map((b) => b.attributes('aria-label')),
        ).toEqual([
            'Rotate the view left',
            'Rotate the view right',
            'Reset the rotation',
        ]);
    });

    it('gives every button a 44 px target and a native button type, so Tab, Enter and Space work', () => {
        const wrapper = mount(SceneZoomControls, {
            props: { rotatable: true },
            global,
        });

        for (const button of wrapper.findAll('button')) {
            expect(button.attributes('type')).toBe('button');
            expect(button.classes()).toContain('size-11');
            expect(button.attributes('aria-label')).toBeTruthy();
        }
    });

    it('emits one event per button', async () => {
        const wrapper = mount(SceneZoomControls, {
            props: { rotatable: true },
            global,
        });

        await wrapper.get('[data-rotate="left"]').trigger('click');
        await wrapper.get('[data-rotate="right"]').trigger('click');
        await wrapper.get('[data-rotate="reset"]').trigger('click');

        expect(wrapper.emitted('rotateLeft')).toHaveLength(1);
        expect(wrapper.emitted('rotateRight')).toHaveLength(1);
        expect(wrapper.emitted('resetRotation')).toHaveLength(1);
    });

    it('announces the new orientation, politely, and nothing on first render', async () => {
        const wrapper = mount(SceneZoomControls, {
            props: { rotatable: true, orientation: { quarterTurns: 0 } },
            global,
        });
        const status = wrapper.get('[role="status"]');

        expect(status.text()).toBe('');

        await wrapper.setProps({ orientation: { quarterTurns: 2 } });
        expect(status.text()).toBe('View rotated by 180°');

        await wrapper.setProps({ orientation: { quarterTurns: 1 } });
        expect(status.text()).toBe('View rotated by 90° clockwise');

        await wrapper.setProps({ orientation: { quarterTurns: 0 } });
        expect(status.text()).toBe('View in plan orientation');
    });

    it('starts quiet even when it is handed a turned view', () => {
        const wrapper = mount(SceneZoomControls, {
            props: { rotatable: true, orientation: { quarterTurns: 2 } },
            global,
        });

        expect(wrapper.get('[role="status"]').text()).toBe('');
    });
});
