<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
/** Who may see the event, re-entry, and what the public sees of attendees. */
const visibility = defineModel<Konventix.Event.Data.EventData['visibility']>(
    'visibility',
    { required: true },
);
const reentryPolicy = defineModel<
    Konventix.Event.Data.EventData['reentryPolicy']
>('reentryPolicy', { required: true });
const attendeeListVisibility = defineModel<
    Konventix.Event.Data.EventData['attendeeListVisibility']
>('attendeeListVisibility', { required: true });
const seatNamesPublic = defineModel<boolean>('seatNamesPublic', {
    required: true,
});
const seatNamesAttendees = defineModel<boolean>('seatNamesAttendees', {
    required: true,
});

defineProps<{ errors: Partial<Record<string, string>> }>();
</script>

<template>
    <div class="grid grid-cols-2 gap-4">
        <div class="grid gap-2">
            <Label for="edit-visibility">{{ $t('Visibility') }}</Label>
            <NativeSelect id="edit-visibility" v-model="visibility">
                <option value="public">
                    {{ $t('Public') }}
                </option>
                <option value="unlisted">
                    {{ $t('Unlisted') }}
                </option>
            </NativeSelect>
        </div>
        <div class="grid gap-2">
            <Label for="edit-reentry">{{ $t('Re-entry policy') }}</Label>
            <NativeSelect id="edit-reentry" v-model="reentryPolicy">
                <option value="unlimited">
                    {{ $t('Unlimited') }}
                </option>
                <option value="once_per_day">
                    {{ $t('Once per day') }}
                </option>
                <option value="once_only">
                    {{ $t('Once only') }}
                </option>
            </NativeSelect>
        </div>
    </div>
    <div class="grid gap-2">
        <Label for="edit-attendee-list">{{ $t('Attendee list') }}</Label>
        <NativeSelect
            id="edit-attendee-list"
            v-model="attendeeListVisibility"
            aria-describedby="edit-attendee-list-hint"
        >
            <option value="off">{{ $t('Off') }}</option>
            <option value="members">
                {{ $t('Count for everyone, names for signed-in members') }}
            </option>
            <option value="public">
                {{ $t('Names for everyone') }}
            </option>
        </NativeSelect>
        <p id="edit-attendee-list-hint" class="text-sm text-text-muted">
            {{
                $t(
                    'Only confirmed registrants who opted in on their profile are ever named, by username.',
                )
            }}
        </p>
        <InputError :message="errors.attendeeListVisibility" />
    </div>
    <div class="grid gap-2">
        <label class="flex items-start gap-2 text-sm" for="edit-seat-names">
            <input
                id="edit-seat-names"
                v-model="seatNamesPublic"
                type="checkbox"
                class="mt-1 size-4 accent-accent"
                aria-describedby="edit-seat-names-hint"
            />
            <span>
                <span class="block">{{
                    $t('Names on the public seating plan')
                }}</span>
                <span id="edit-seat-names-hint" class="block text-text-muted">{{
                    $t(
                        'Only people who opted in on their profile are ever named, by username, on the place that is theirs.',
                    )
                }}</span>
            </span>
        </label>
        <InputError :message="errors.seatNamesPublic" />
    </div>
    <div class="grid gap-2">
        <label
            class="flex items-start gap-2 text-sm"
            for="edit-seat-names-attendees"
        >
            <input
                id="edit-seat-names-attendees"
                v-model="seatNamesAttendees"
                type="checkbox"
                class="mt-1 size-4 accent-accent"
                aria-describedby="edit-seat-names-attendees-hint"
            />
            <span>
                <span class="block">{{
                    $t('Usernames on the seating plan for signed-in attendees')
                }}</span>
                <span
                    id="edit-seat-names-attendees-hint"
                    class="block text-text-muted"
                    >{{
                        $t(
                            'Signed-in attendees of this event see the username on every occupied place, whatever the person chose for the public plan. Never the real name. Tell your attendees.',
                        )
                    }}</span
                >
            </span>
        </label>
        <InputError :message="errors.seatNamesAttendees" />
    </div>
</template>
