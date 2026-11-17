// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ModeEditor from './ModeEditor.vue';

const provisionings = [
    { value: 'none', label: 'No server, played by hand' },
    { value: 'spawnpoint', label: 'Spawnpoint lease' },
    { value: 'catalogue', label: 'Free server from the catalogue' },
] as Konventix.GameOps.Data.ProvisioningOptionData[];

const mountEditor = (provisioning: string) =>
    mount(ModeEditor, {
        props: {
            errors: {},
            provisionings,
            templates: null,
            modelValue: [
                {
                    id: '01m5jj01hk2y8qnz5d2dkzfngt',
                    key: 'competitive',
                    name: 'Competitive',
                    teamSize: 5,
                    provisioning,
                    spawnpointTemplate:
                        provisioning === 'spawnpoint'
                            ? 'cs2-competitive'
                            : null,
                    ttlSeconds: provisioning === 'spawnpoint' ? 7200 : null,
                    leadMinutes: provisioning === 'none' ? null : 10,
                },
            ] as Konventix.GameOps.Data.GameModeInput[],
        },
        global: {
            mocks: {
                $t: (key: string) => key,
            },
        },
    });

describe('ModeEditor', () => {
    it('asks for a template, a lifetime and a lead only for a Spawnpoint lease', () => {
        const wrapper = mountEditor('spawnpoint');

        expect(wrapper.find('#mode-0-template').exists()).toBe(true);
        expect(wrapper.find('#mode-0-ttl').exists()).toBe(true);
        expect(wrapper.find('#mode-0-lead').exists()).toBe(true);
    });

    it('asks only for a lead for a catalogue server', () => {
        const wrapper = mountEditor('catalogue');

        expect(wrapper.find('#mode-0-template').exists()).toBe(false);
        expect(wrapper.find('#mode-0-ttl').exists()).toBe(false);
        expect(wrapper.find('#mode-0-lead').exists()).toBe(true);
    });

    it('asks for no server setting at all for a mode played by hand', () => {
        const wrapper = mountEditor('none');

        expect(wrapper.find('#mode-0-template').exists()).toBe(false);
        expect(wrapper.find('#mode-0-ttl').exists()).toBe(false);
        expect(wrapper.find('#mode-0-lead').exists()).toBe(false);
        expect(
            wrapper
                .find('#mode-0-provisioning')
                .findAll('option')
                .map((option) => option.text()),
        ).toEqual(provisionings.map((option) => option.label));
    });
});
