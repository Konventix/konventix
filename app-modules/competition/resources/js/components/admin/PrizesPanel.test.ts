// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, reactive } from 'vue';
import PrizesPanel from './PrizesPanel.vue';

/**
 * Validation errors are keyed by row index (`prizes.1.prize`), so moving or
 * removing a row must drop them: otherwise row 1's error would show under
 * the row that slid into its position (task 8 review).
 */
const state = vi.hoisted(() => ({
    clearErrors: vi.fn(),
    form: null as null | Record<string, unknown>,
}));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        state.form = reactive({
            ...data,
            errors: {},
            isDirty: false,
            processing: false,
            clearErrors: state.clearErrors,
            defaults: vi.fn(),
            put: vi.fn(),
        });

        return state.form;
    },
}));

vi.mock('@/routes/admin/competitions/prizes', () => ({
    update: () => ({ url: '/prizes' }),
}));
vi.mock('@/composables/useUnsavedChanges', () => ({
    useUnsavedChanges: vi.fn(),
}));
vi.mock('@/composables/useAdminCapabilities', () => ({
    useAdminCapabilities: () => ({ canManageMedia: { value: false } }),
}));
vi.mock('@/components/admin/MediaPicker.vue', () => ({
    default: defineComponent({ render: () => null }),
}));

function prize(id: string, placement: string) {
    return {
        id,
        placement,
        prize: `${placement} prize`,
        description: null,
        imageMediaId: null,
        sponsorId: null,
    };
}

function render() {
    return mount(PrizesPanel, {
        props: {
            competitionId: 'c1',
            canManage: true,
            panel: {
                brandId: 'b1',
                prizes: [prize('p1', 'First'), prize('p2', 'Second')],
                sponsors: [],
                media: [],
            },
        },
        global: {
            mocks: {
                $t: (key: string, params: Record<string, string> = {}) =>
                    key.replace(/:(\w+)/g, (_, name) => params[name] ?? name),
            },
        },
    });
}

describe('PrizesPanel', () => {
    beforeEach(() => state.clearErrors.mockClear());

    it('drops row-indexed errors when a row moves', async () => {
        const wrapper = render();

        await wrapper.find('[aria-label="Move First down"]').trigger('click');

        expect(state.clearErrors).toHaveBeenCalledTimes(1);
    });

    it('drops row-indexed errors when a row is removed', async () => {
        const wrapper = render();

        await wrapper.find('[aria-label="Remove First"]').trigger('click');

        expect(state.clearErrors).toHaveBeenCalledTimes(1);
        expect((state.form as { prizes: unknown[] }).prizes).toHaveLength(1);
    });
});
