// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ProfileDisclosureFields from './ProfileDisclosureFields.vue';

/**
 * ADR-0089 §1: the seat-plan consent is a checkbox of its own beside the
 * attendee-list one — off unless the account says otherwise, posted under its
 * own name, described by its hint and, when refused, by its error.
 */
function mountFields(
    props: Partial<InstanceType<typeof ProfileDisclosureFields>['$props']> = {},
) {
    return mount(ProfileDisclosureFields, {
        props: {
            listedInAttendees: false,
            showSeatPublicly: false,
            errors: {},
            ...props,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

function box(wrapper: ReturnType<typeof mountFields>, name: string) {
    return wrapper.get<HTMLInputElement>(`input[name="${name}"]`);
}

describe('ProfileDisclosureFields', () => {
    it('offers both consents unchecked for a fresh account', () => {
        const wrapper = mountFields();

        expect(box(wrapper, 'listedInAttendees').element.checked).toBe(false);
        expect(box(wrapper, 'showSeatPublicly').element.checked).toBe(false);
    });

    it('keeps the two choices apart: the seat plan one reads only its own value', () => {
        const attendees = mountFields({ listedInAttendees: true });

        expect(box(attendees, 'listedInAttendees').element.checked).toBe(true);
        expect(box(attendees, 'showSeatPublicly').element.checked).toBe(false);

        const seat = mountFields({ showSeatPublicly: true });

        expect(box(seat, 'listedInAttendees').element.checked).toBe(false);
        expect(box(seat, 'showSeatPublicly').element.checked).toBe(true);
    });

    it('posts a checked box as 1 under its own name', () => {
        const wrapper = mountFields({ showSeatPublicly: true });
        const control = box(wrapper, 'showSeatPublicly').element;

        expect(control.type).toBe('checkbox');
        expect(control.value).toBe('1');
        expect(control.name).toBe('showSeatPublicly');
    });

    it('says in words what the seat plan consent shows and where', () => {
        const text = mountFields().text();

        expect(text).toContain('Show my username on the seating plan');
        expect(text).toContain(
            'Only your username, only on seating plans where the organizer allows names, and only on the place that is yours.',
        );
    });

    it('describes the control by its hint, and by its error once refused', () => {
        const calm = box(mountFields(), 'showSeatPublicly').element;

        expect(calm.getAttribute('aria-describedby')).toBe(
            'showSeatPublicly-hint',
        );
        expect(calm.getAttribute('aria-invalid')).toBeNull();

        const refused = mountFields({
            errors: {
                showSeatPublicly:
                    'The show seat publicly field must be true or false.',
            },
        });
        const control = box(refused, 'showSeatPublicly').element;

        expect(control.getAttribute('aria-invalid')).toBe('true');
        expect(control.getAttribute('aria-describedby')).toBe(
            'showSeatPublicly-hint showSeatPublicly-error',
        );
        expect(refused.text()).toContain('must be true or false');
    });
});
