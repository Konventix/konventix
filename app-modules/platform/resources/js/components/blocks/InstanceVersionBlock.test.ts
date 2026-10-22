// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import InstanceVersionBlock from './InstanceVersionBlock.vue';

/**
 * The footer's version line is a block now (D-PLT-18). The server hands it a
 * prefix and the public version; it adds nothing of its own.
 */
describe('InstanceVersionBlock', () => {
    it('prints the prefix and the version it is handed', () => {
        const wrapper = mount(InstanceVersionBlock, {
            props: { prefix: 'Version', version: '0.34' },
        });

        expect(wrapper.get('[data-test="instance-version"]').text()).toBe(
            'Version 0.34',
        );
    });

    it('prints an operator-chosen prefix as it is', () => {
        const wrapper = mount(InstanceVersionBlock, {
            props: { prefix: 'Release', version: 'dev' },
        });

        expect(wrapper.text()).toBe('Release dev');
    });
});
