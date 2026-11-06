<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { useFormField } from '@/composables/useFormField';

/**
 * The two consents of the profile form that disclose where a person will be
 * (settings/profile): to be named — by username — on an event's attendee list and
 * its public crew section (ADR-0064 §1; one switch for both, decided
 * 2026-11-05) and on its public seat plan (ADR-0089 §1). Two choices, never
 * one: a public profile is not a consent to be listed next to an event, and a
 * place on the plan says where somebody will sit, which a list does not.
 *
 * Plain checkboxes, as the form posts them: a checked one arrives as `1`, an
 * unchecked one is absent, which the server reads as "no" — so the default is
 * off and a form that never rendered the box cannot switch it on.
 */
const props = defineProps<{
    listedInAttendees: boolean;
    showSeatPublicly: boolean;
    errors: Partial<Record<'listedInAttendees' | 'showSeatPublicly', string>>;
}>();

const fields = {
    listedInAttendees: useFormField('listedInAttendees', { hint: true }),
    showSeatPublicly: useFormField('showSeatPublicly', { hint: true }),
};
</script>

<template>
    <div class="grid gap-4" data-profile-disclosure>
        <div class="grid gap-2">
            <label class="flex items-start gap-2 text-sm">
                <input
                    type="checkbox"
                    name="listedInAttendees"
                    value="1"
                    class="mt-1 size-4 accent-accent"
                    :checked="props.listedInAttendees"
                    v-bind="
                        fields.listedInAttendees.inputAttrs(
                            props.errors.listedInAttendees,
                        )
                    "
                />
                <span>
                    <span class="block">{{
                        $t(
                            'List me as an attendee or crew member on event pages',
                        )
                    }}</span>
                    <span
                        :id="fields.listedInAttendees.hintId"
                        class="block text-text-muted"
                        >{{
                            $t(
                                'Only your username, and only where the organizer shows the list. This one choice covers both the attendee list and the crew section. An attendee is listed once the registration is confirmed.',
                            )
                        }}</span
                    >
                </span>
            </label>
            <InputError
                :id="fields.listedInAttendees.errorId"
                class="mt-2"
                :message="props.errors.listedInAttendees"
            />
        </div>

        <div class="grid gap-2">
            <label class="flex items-start gap-2 text-sm">
                <input
                    type="checkbox"
                    name="showSeatPublicly"
                    value="1"
                    class="mt-1 size-4 accent-accent"
                    :checked="props.showSeatPublicly"
                    v-bind="
                        fields.showSeatPublicly.inputAttrs(
                            props.errors.showSeatPublicly,
                        )
                    "
                />
                <span>
                    <span class="block">{{
                        $t('Show my username on the seating plan')
                    }}</span>
                    <span
                        :id="fields.showSeatPublicly.hintId"
                        class="block text-text-muted"
                        >{{
                            $t(
                                'Only your username, only on seating plans where the organizer allows names, and only on the place that is yours.',
                            )
                        }}</span
                    >
                </span>
            </label>
            <InputError
                :id="fields.showSeatPublicly.errorId"
                class="mt-2"
                :message="props.errors.showSeatPublicly"
            />
        </div>
    </div>
</template>
