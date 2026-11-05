<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { store, update } from '@/routes/admin/events/staffing/shifts';
import {
    composeWindow,
    dayLabel,
    formatNightEnd,
    newRole,
    shiftBody,
    suggestShiftDay,
    wallClockTime,
} from '../../lib/roster';
import type { EditableRole } from '../../lib/roster';
import { actingShift } from '../../lib/rosterActions';
import RoleFieldset from './RoleFieldset.vue';

type Shift = Konventix.Staffing.Data.RosterShiftData;

/**
 * Create and edit one shift (design §4.2): team, title, day, start and end
 * on the event's wall clock, and its roles inline. A new shift is a draft
 * until Publish. The times are wall-clock digits the server reads in the
 * event's zone (`ShiftInput`), so nothing here converts them.
 *
 * An edit names the version it was made against; a stale one is refused
 * under `version` and the roster reloads, the form with it — the other
 * person's change wins and the banner says so (design §4.6).
 *
 * The roles list is `manage-shift-roles`' (spec §5): without it the stored
 * roles show read-only and go back unchanged, and a new shift has none.
 * There is no badge-role field: every crew ticket is `crew` (#661), so a new
 * role sends that and a stored one sends back what it had.
 *
 * A new shift opens with the likely day already chosen (#668): the day the
 * roster shows, else the team's first free day, else the last one. It follows
 * the team while nobody has touched the day, and never replaces a day the
 * person picked.
 */
const props = withDefaults(
    defineProps<{
        open: boolean;
        /** Null creates a shift. */
        shift: Shift | null;
        roster: Konventix.Staffing.Data.RosterData;
        /** The roster's day filter: the day it is showing, if it shows one. */
        shownDayId?: string | null;
        /** The roster's team filter. */
        shownTeamId?: string | null;
    }>(),
    { shownDayId: null, shownTeamId: null },
);

const emit = defineEmits<{ 'update:open': [boolean] }>();

const form = useForm<{
    teamId: string;
    title: string;
    day: string;
    startTime: string;
    endTime: string;
    roles: EditableRole[];
    version: number;
}>({
    teamId: '',
    title: '',
    day: '',
    startTime: '',
    endTime: '',
    roles: [],
    version: 0,
});

useUnsavedChanges(() => props.open && form.isDirty);

/** Set once the person picks a day: from then on no suggestion replaces it. */
const dayChosen = ref(false);

const canEditRoles = computed(() => props.roster.can.manageShiftRoles);
const formRoot = ref<HTMLFormElement | null>(null);
const conflict = ref<string | null>(null);
const scope = computed(() => `shift-editor-${props.shift?.id ?? 'new'}`);
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

const fields = computed(() => ({
    teamId: useFormField('teamId', { scope: scope.value }),
    title: useFormField('title', { scope: scope.value }),
    day: useFormField('day', { scope: scope.value }),
    startTime: useFormField('startTime', { scope: scope.value }),
    endTime: useFormField('endTime', { scope: scope.value, hint: true }),
}));

/** Where a shift that runs past midnight ends: the result, not the rule. */
const nightEnd = computed(() =>
    formatNightEnd(
        props.roster.event.days.find((d) => d.dayId === form.day)?.date ?? '',
        form.startTime,
        form.endTime,
        props.roster.event.timezone,
    ),
);

function suggestedDay(teamId: string): string {
    return suggestShiftDay({
        days: props.roster.event.days,
        shifts: props.roster.shifts,
        teamId,
        shownDayId: props.shownDayId,
    });
}

function teamFor(shift: Shift | null): string {
    if (shift !== null) {
        return shift.teamId;
    }

    const teams = props.roster.teams;

    if (teams.length === 1) {
        return teams[0].id;
    }

    return teams.some((team) => team.id === props.shownTeamId)
        ? (props.shownTeamId ?? '')
        : '';
}

function seed(shift: Shift | null): void {
    const tz = props.roster.event.timezone;
    const teamId = teamFor(shift);

    dayChosen.value = false;
    form.defaults({
        teamId,
        title: shift?.title ?? '',
        day: shift === null ? suggestedDay(teamId) : (shift.dayId ?? ''),
        startTime: shift ? wallClockTime(shift.startsAt, tz) : '',
        endTime: shift ? wallClockTime(shift.endsAt, tz) : '',
        roles: shift
            ? shift.roles.map((role) =>
                  newRole({
                      id: role.id,
                      name: role.name,
                      admissionRole: role.admissionRole,
                      requiredHeadcount: role.requiredHeadcount,
                  }),
              )
            : canEditRoles.value
              ? [newRole()]
              : [],
        version: shift?.version ?? 0,
    });
    form.reset();
}

watch(
    () => props.open,
    (open) => {
        form.clearErrors();
        conflict.value = null;

        if (open) {
            seed(props.shift);
        }
    },
    { immediate: true },
);

// A team picked after the dialog opened can have a different first free day.
watch(
    () => form.teamId,
    (teamId) => {
        if (props.open && props.shift === null && !dayChosen.value) {
            form.day = suggestedDay(teamId);
        }
    },
);

/** After a version conflict: the fresh shift, or close when a filter hid it. */
function reloadAfterConflict(): void {
    router.reload({
        only: ['roster'],
        onSuccess: () => {
            const fresh = props.roster.shifts.find(
                (s) => s.id === props.shift?.id,
            );

            if (fresh === undefined) {
                emit('update:open', false);

                return;
            }

            seed(fresh);
        },
    });
}

function submit(): void {
    const day = props.roster.event.days.find((d) => d.dayId === form.day);

    if (day === undefined) {
        form.setError('day', trans('Pick a day.'));
        void focusFirstInvalid(formRoot.value);

        return;
    }

    actingShift.value = null;
    conflict.value = null;

    // The row a new shift starts with is an example, not an entry: one left
    // blank is dropped here rather than refused by the server. Dropped from
    // the form itself, so the indexes of any refusal still match its rows.
    form.roles = form.roles.filter(
        (role) => role.id !== null || role.name.trim() !== '',
    );

    const span = composeWindow(
        day.date,
        form.startTime,
        form.endTime,
        props.roster.event.timezone,
    );
    const payload = form.transform((data) =>
        shiftBody({
            teamId: data.teamId,
            title: data.title,
            ...span,
            roles: data.roles,
            ...(props.shift ? { version: data.version } : {}),
        }),
    );
    const options = {
        preserveScroll: true,
        onSuccess: () => emit('update:open', false),
        onError: (refused: Record<string, string>) => {
            if (refused.version) {
                conflict.value = refused.version;
                reloadAfterConflict();

                return;
            }

            void focusFirstInvalid(formRoot.value);
        },
    };

    if (props.shift) {
        payload.put(
            update({ event: props.roster.event.id, shift: props.shift.id }).url,
            options,
        );
    } else {
        payload.post(store(props.roster.event.id).url, options);
    }
}
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(value: boolean) => emit('update:open', value)"
    >
        <DialogContent class="sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle>
                    {{ shift ? $t('Edit shift') : $t('New shift') }}
                </DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Times are on the event’s clock (:timezone). A new shift stays a draft until you publish it.',
                            { timezone: roster.event.timezone },
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <form
                ref="formRoot"
                class="flex flex-col gap-4"
                novalidate
                @submit.prevent="submit"
            >
                <p
                    v-if="conflict || errors.shift"
                    role="alert"
                    class="rounded-md border border-warning px-3 py-2 text-sm"
                >
                    {{ conflict ?? errors.shift }}
                </p>

                <div class="grid items-start gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label :for="fields.teamId.id">{{ $t('Team') }}</Label>
                        <NativeSelect
                            v-model="form.teamId"
                            v-bind="fields.teamId.inputAttrs(errors.teamId)"
                        >
                            <option value="" disabled>
                                {{ $t('Choose a team') }}
                            </option>
                            <option
                                v-for="team in roster.teams"
                                :key="team.id"
                                :value="team.id"
                            >
                                {{ team.name }}
                            </option>
                        </NativeSelect>
                        <InputError
                            :id="fields.teamId.errorId"
                            :message="errors.teamId"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="fields.title.id">{{ $t('Title') }}</Label>
                        <Input
                            v-model="form.title"
                            v-bind="fields.title.inputAttrs(errors.title)"
                            maxlength="120"
                        />
                        <InputError
                            :id="fields.title.errorId"
                            :message="errors.title"
                        />
                    </div>
                </div>

                <div class="grid items-start gap-4 sm:grid-cols-3">
                    <div class="grid gap-2">
                        <Label :for="fields.day.id">{{ $t('Day') }}</Label>
                        <NativeSelect
                            v-model="form.day"
                            v-bind="fields.day.inputAttrs(errors.day)"
                            @change="dayChosen = true"
                        >
                            <option value="" disabled>
                                {{ $t('Choose a day') }}
                            </option>
                            <option
                                v-for="day in roster.event.days"
                                :key="day.dayId"
                                :value="day.dayId"
                            >
                                {{ dayLabel(day) }}
                            </option>
                        </NativeSelect>
                        <InputError
                            :id="fields.day.errorId"
                            :message="errors.day"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="fields.startTime.id">{{
                            $t('Start time')
                        }}</Label>
                        <Input
                            v-model="form.startTime"
                            v-bind="
                                fields.startTime.inputAttrs(errors.startsAt)
                            "
                            type="time"
                            step="900"
                        />
                        <InputError
                            :id="fields.startTime.errorId"
                            :message="errors.startsAt"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="fields.endTime.id">{{
                            $t('End time')
                        }}</Label>
                        <Input
                            v-model="form.endTime"
                            v-bind="fields.endTime.inputAttrs(errors.endsAt)"
                            type="time"
                            step="900"
                        />
                        <InputError
                            :id="fields.endTime.errorId"
                            :message="errors.endsAt"
                        />
                    </div>
                </div>
                <p
                    v-show="nightEnd !== null"
                    :id="fields.endTime.hintId"
                    class="-mt-2 text-sm text-text-muted"
                    data-test="shift-night-end"
                >
                    {{ $t('Ends :moment.', { moment: nightEnd ?? '' }) }}
                </p>

                <div v-if="!canEditRoles" class="flex flex-col gap-2">
                    <h3 class="text-sm font-medium">{{ $t('Roles') }}</h3>
                    <ul v-if="form.roles.length > 0" class="text-sm">
                        <li v-for="role in form.roles" :key="role.key">
                            {{ role.name }} · ×{{ role.requiredHeadcount }}
                        </li>
                    </ul>
                    <p v-else class="text-sm text-text-muted">
                        {{ $t('This shift has no roles yet.') }}
                    </p>
                </div>

                <RoleFieldset
                    v-else
                    v-model:roles="form.roles"
                    :scope="scope"
                    :errors="errors"
                />

                <div class="flex items-center gap-3">
                    <Button
                        type="button"
                        variant="secondary"
                        :disabled="form.processing"
                        @click="emit('update:open', false)"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button type="submit" :disabled="form.processing">
                        {{ shift ? $t('Save shift') : $t('Create shift') }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        class="text-sm text-warning"
                        role="status"
                        >{{ $t('Unsaved changes') }}</span
                    >
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
