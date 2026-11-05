// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';

const posted = vi.hoisted(() => ({ body: null as unknown }));

vi.mock('laravel-vue-i18n', () => ({
    getActiveLanguage: () => 'en',
    trans: (key: string) => key,
}));
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        router: { reload: vi.fn() },
        // Just enough of `useForm` for the dialog: data on the object,
        // defaults/reset/transform/post, no network.
        useForm: (initial: Record<string, unknown>) => {
            let defaults = structuredClone(initial);
            let transformer: (data: never) => unknown = (data) => data;
            const form = reactive({
                ...structuredClone(initial),
                errors: {} as Record<string, string>,
                processing: false,
                isDirty: false,
                defaults(next: Record<string, unknown>) {
                    defaults = structuredClone(next);
                },
                reset() {
                    Object.assign(form, structuredClone(defaults));
                },
                clearErrors() {
                    form.errors = {};
                },
                setError(field: string, message: string) {
                    form.errors[field] = message;
                },
                transform(fn: (data: never) => unknown) {
                    transformer = fn;

                    return form;
                },
                post() {
                    posted.body = transformer({ ...form } as never);
                },
                put() {
                    posted.body = transformer({ ...form } as never);
                },
            });

            return form;
        },
    };
});
vi.mock('@/routes/admin/events/staffing/shifts', () => ({
    store: () => ({ url: '/shifts' }),
    update: () => ({ url: '/shift' }),
}));
vi.mock('../../lib/rosterActions', () => ({ actingShift: ref(null) }));
vi.mock('@/composables/useUnsavedChanges', () => ({
    useUnsavedChanges: () => undefined,
}));

import ShiftEditorDialog from './ShiftEditorDialog.vue';

const passThrough = { template: '<div><slot /></div>' };
const days = [
    { dayId: 'd1', date: '2026-11-20', label: null },
    { dayId: 'd2', date: '2026-11-21', label: null },
    { dayId: 'd3', date: '2026-11-22', label: null },
];
const team = (id: string) => ({ id, name: `Team ${id}` });

function roster(over: Record<string, unknown> = {}) {
    return {
        event: {
            id: 'e1',
            name: 'LAN',
            slug: 'lan',
            timezone: 'Europe/Berlin',
            days,
        },
        teams: [team('t1'), team('t2')],
        shifts: [],
        can: { manageShiftRoles: true },
        ...over,
    } as never;
}

function mountEditor(props: Record<string, unknown> = {}) {
    return mount(ShiftEditorDialog, {
        props: { open: true, shift: null, roster: roster(), ...props },
        global: {
            mocks: {
                $t: (k: string, r?: Record<string, string>) =>
                    k.replace(/:(\w+)/g, (_, n) => r?.[n] ?? ''),
            },
            stubs: {
                Dialog: passThrough,
                DialogContent: passThrough,
                DialogHeader: passThrough,
                DialogTitle: passThrough,
                DialogDescription: passThrough,
                // The real one asks for an SSR context a test has none of.
                NativeSelect: {
                    props: ['modelValue'],
                    emits: ['update:modelValue'],
                    template:
                        '<select :value="modelValue" @change="$emit(\'update:modelValue\', $event.target.value)"><slot /></select>',
                },
            },
        },
    });
}

const daySelect = (wrapper: ReturnType<typeof mountEditor>) =>
    wrapper.findAll('select')[1];

describe('ShiftEditorDialog (#660)', () => {
    it('lays the time row out from the top, so a hint cannot stretch a column', () => {
        const wrapper = mountEditor();
        const row = wrapper
            .findAll('div.grid')
            .find((node) => node.classes().includes('sm:grid-cols-3'));

        expect(row?.classes()).toContain('items-start');
        // The explanation of a night shift sits outside the row, under it.
        expect(row?.find('[data-test="shift-night-end"]').exists()).toBe(false);
    });

    it('has no badge-role field, and says what a night shift ends as', async () => {
        const wrapper = mountEditor();

        expect(wrapper.text()).not.toContain('Badge role');

        const night = () => wrapper.find('[data-test="shift-night-end"]');
        const shown = () =>
            (night().element as HTMLElement).style.display !== 'none';

        await daySelect(wrapper).setValue('d1');
        expect(shown()).toBe(false);

        await wrapper.find('input[type="time"]').setValue('22:00');
        await wrapper.findAll('input[type="time"]')[1].setValue('02:00');

        expect(shown()).toBe(true);
        expect(night().text()).toMatch(/Saturday, November 21.*02:00/);
        expect(wrapper.text()).not.toContain('next morning');
    });

    it('lists a stored role without its badge role when roles are read-only', () => {
        const wrapper = mountEditor({
            shift: {
                id: 's1',
                teamId: 't1',
                title: 'Door',
                startsAt: '2026-11-20T18:00:00+01:00',
                endsAt: '2026-11-20T22:00:00+01:00',
                dayId: 'd1',
                version: 2,
                roles: [
                    {
                        id: 'r1',
                        name: 'Scanner',
                        admissionRole: 'vip',
                        requiredHeadcount: 2,
                    },
                ],
            },
            roster: roster({ can: { manageShiftRoles: false } }),
        });

        expect(wrapper.text()).toContain('Scanner');
        expect(wrapper.text()).not.toContain('vip');
        expect(wrapper.text()).not.toContain('badge role');
    });

    it('sends crew for a new role and what it had for a stored one', async () => {
        const wrapper = mountEditor({
            shift: {
                id: 's1',
                teamId: 't1',
                title: 'Door',
                startsAt: '2026-11-20T18:00:00+01:00',
                endsAt: '2026-11-20T22:00:00+01:00',
                dayId: 'd1',
                version: 2,
                roles: [
                    {
                        id: 'r1',
                        name: 'Scanner',
                        admissionRole: 'vip',
                        requiredHeadcount: 2,
                    },
                ],
            },
        });

        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Add role')
            ?.trigger('click');
        await wrapper.findAll('input[maxlength="80"]')[1].setValue('Runner');
        await wrapper.find('form').trigger('submit');

        expect(
            (posted.body as { roles: { admissionRole: string }[] }).roles.map(
                (role) => role.admissionRole,
            ),
        ).toEqual(['vip', 'crew']);
    });

    it('drops the example row left blank instead of refusing the shift', async () => {
        const wrapper = mountEditor();

        await wrapper.findAll('select')[0].setValue('t1');
        await wrapper.find('input[maxlength="120"]').setValue('Door');
        await wrapper.findAll('input[type="time"]')[0].setValue('18:00');
        await wrapper.findAll('input[type="time"]')[1].setValue('22:00');
        await wrapper.find('form').trigger('submit');

        expect((posted.body as { roles: unknown[] }).roles).toEqual([]);
    });
});

describe('ShiftEditorDialog default day (#668)', () => {
    it('opens a new shift on the day the roster shows', () => {
        const wrapper = mountEditor({ shownDayId: 'd2' });

        expect(daySelect(wrapper).element.value).toBe('d2');
    });

    it('falls back to the first day the team has no shift on', () => {
        const wrapper = mountEditor({
            roster: roster({
                teams: [team('t1')],
                shifts: [{ teamId: 't1', dayId: 'd1', state: 'published' }],
            }),
        });

        expect(daySelect(wrapper).element.value).toBe('d2');
    });

    it('follows the team until the day has been picked by hand', async () => {
        const wrapper = mountEditor({
            roster: roster({
                shifts: [
                    { teamId: 't1', dayId: 'd1', state: 'published' },
                    { teamId: 't2', dayId: 'd1', state: 'published' },
                    { teamId: 't2', dayId: 'd2', state: 'published' },
                ],
            }),
        });

        expect(daySelect(wrapper).element.value).toBe('d3');

        await wrapper.findAll('select')[0].setValue('t1');
        expect(daySelect(wrapper).element.value).toBe('d2');

        await daySelect(wrapper).setValue('d1');
        await daySelect(wrapper).trigger('change');
        await wrapper.findAll('select')[0].setValue('t2');
        expect(daySelect(wrapper).element.value).toBe('d1');
    });

    it('never moves the day of a shift that is being edited', () => {
        const wrapper = mountEditor({
            shownDayId: 'd3',
            shift: {
                id: 's1',
                teamId: 't1',
                title: 'Door',
                startsAt: '2026-11-21T18:00:00+01:00',
                endsAt: '2026-11-21T22:00:00+01:00',
                dayId: 'd2',
                version: 1,
                roles: [],
            },
        });

        expect(daySelect(wrapper).element.value).toBe('d2');
    });

    it('leaves the day empty for an event without days', () => {
        const wrapper = mountEditor({
            roster: roster({
                event: {
                    id: 'e1',
                    name: 'LAN',
                    slug: 'lan',
                    timezone: 'Europe/Berlin',
                    days: [],
                },
            }),
        });

        expect(daySelect(wrapper).element.value).toBe('');
    });
});
