// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import { t } from '../lib/i18n';
import ScanScreen from './ScanScreen.vue';

/**
 * What the scan screen does for the PIN lock (#657): the lock button exists
 * only where a lock works, and while locked the camera rests, the keyboard
 * wedge and a late camera code are ignored, and the screen is inert.
 */
vi.mock('../lib/useCameraPicker', () => ({
    useCameraPicker: () => ({
        available: { value: false },
        cameras: { value: [] },
        refresh: vi.fn(),
        start: vi.fn(),
        stop: vi.fn(),
        choose: vi.fn(),
    }),
}));
vi.mock('../lib/wakelock', () => ({
    keepAwake: () => async () => undefined,
    keepAwakeWhileVisible: () => () => undefined,
}));

const CameraStub = defineComponent({
    props: { active: Boolean },
    emits: ['code', 'ready', 'error'],
    template: '<div data-test="camera" :data-active="String(active)" />',
});

function mountScan(props: Record<string, unknown> = {}) {
    return mount(ScanScreen, {
        attachTo: document.body,
        props: {
            eventName: 'Event',
            checkpointName: 'Gate',
            stationLabel: null,
            syncState: 'synced',
            queued: 0,
            rejectedUnseen: 0,
            rejectedTotal: 0,
            sheetOpen: false,
            direction: 'in',
            verdict: null,
            soundOn: true,
            overlayOpen: false,
            history: [],
            ...props,
        },
        global: {
            mocks: { $t: t },
            stubs: { CameraView: CameraStub, CameraSheet: true },
        },
    });
}

async function typeIntoWedge(
    wrapper: ReturnType<typeof mountScan>,
    code: string,
) {
    const input = wrapper.get('input.wedge');

    await input.setValue(code);
    await input.trigger('keyup.enter');
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('ScanScreen and the PIN lock', () => {
    it('has no lock button without a working lock', () => {
        const wrapper = mountScan();

        expect(wrapper.find('[data-test="lock-button"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('offers a lock button that asks to lock', async () => {
        const wrapper = mountScan({ lockAvailable: true });

        await wrapper.get('[data-test="lock-button"]').trigger('click');

        expect(wrapper.emitted('lock')).toHaveLength(1);
        wrapper.unmount();
    });

    it('says when a PIN is set but cannot be checked on this page', () => {
        const wrapper = mountScan({ lockUnavailable: true });

        expect(wrapper.get('[data-test="lock-unavailable"]').text()).toContain(
            'not secure',
        );
        wrapper.unmount();
    });

    it('turns a keyboard-wedge scan into a code when unlocked', async () => {
        const wrapper = mountScan();

        await typeIntoWedge(wrapper, 'KVX1.abc');

        expect(wrapper.emitted('code')).toEqual([['KVX1.abc']]);
        wrapper.unmount();
    });

    it('ignores the keyboard wedge while locked', async () => {
        const wrapper = mountScan({ locked: true });

        await typeIntoWedge(wrapper, 'KVX1.abc');

        expect(wrapper.emitted('code')).toBeUndefined();
        wrapper.unmount();
    });

    it('ignores a camera code that arrives while locked, and rests the camera', async () => {
        const wrapper = mountScan({ locked: true });
        const camera = wrapper.getComponent(CameraStub);

        expect(camera.attributes('data-active')).toBe('false');

        camera.vm.$emit('code', 'KVX1.late');

        expect(wrapper.emitted('code')).toBeUndefined();
        wrapper.unmount();
    });

    it('runs the camera when unlocked and passes its codes on', () => {
        const wrapper = mountScan();
        const camera = wrapper.getComponent(CameraStub);

        expect(camera.attributes('data-active')).toBe('true');
        camera.vm.$emit('code', 'KVX1.ok');

        expect(wrapper.emitted('code')).toEqual([['KVX1.ok']]);
        wrapper.unmount();
    });

    it('is inert and hidden from assistive technology while locked', () => {
        const locked = mountScan({ locked: true });
        expect(locked.get('section').attributes('inert')).toBeDefined();
        expect(locked.get('section').attributes('aria-hidden')).toBe('true');
        locked.unmount();

        const open = mountScan();
        expect(open.get('section').attributes('inert')).toBeUndefined();
        open.unmount();
    });
});
