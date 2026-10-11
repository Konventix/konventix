<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Plus, Trash2 } from '@lucide/vue';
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
import { composeWindow, dayLabel, wallClockTime } from '../../lib/roster';
import { actingShift } from '../../lib/rosterActions';

type Shift = Konventix.Staffing.Data.RosterShiftData;
type RoleInput = {
    id: string | null;
    name: string;
    admissionRole: string;
    requiredHeadcount: number;
};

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
 */
const props = defineProps<{
    open: boolean;
    /** Null creates a shift. */
    shift: Shift | null;
    roster: Konventix.Staffing.Data.RosterData;
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const form = useForm<{
    teamId: string;
    title: string;
    day: string;
    startTime: string;
    endTime: string;
    roles: RoleInput[];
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
    roles: useFormField('roles', { scope: scope.value }),
}));

function roleField(index: number, name: keyof RoleInput) {
    return useFormField(`roles.${index}.${name}`, { scope: scope.value });
}

function seed(shift: Shift | null): void {
    const tz = props.roster.event.timezone;
    const teams = props.roster.teams;

    form.defaults({
        teamId: shift?.teamId ?? (teams.length === 1 ? teams[0].id : ''),
        title: shift?.title ?? '',
        day: shift?.dayId ?? '',
        startTime: shift ? wallClockTime(shift.startsAt, tz) : '',
        endTime: shift ? wallClockTime(shift.endsAt, tz) : '',
        roles: shift
            ? shift.roles.map((role) => ({
                  id: role.id,
                  name: role.name,
                  admissionRole: role.admissionRole,
                  requiredHeadcount: role.requiredHeadcount,
              }))
            : canEditRoles.value
              ? [
                    {
                        id: null,
                        name: '',
                        admissionRole: 'crew',
                        requiredHeadcount: 1,
                    },
                ]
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

function addRole(): void {
    form.roles.push({
        id: null,
        name: '',
        admissionRole: 'crew',
        requiredHeadcount: 1,
    });
}

function removeRole(index: number): void {
    form.roles.splice(index, 1);
}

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

    const span = composeWindow(
        day.date,
        form.startTime,
        form.endTime,
        props.roster.event.timezone,
    );
    const payload = form.transform((data) => ({
        teamId: data.teamId,
        title: data.title,
        ...span,
        roles: data.roles,
        ...(props.shift ? { version: data.version } : {}),
    }));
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
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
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

                <div class="grid gap-4 sm:grid-cols-2">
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

                <div class="grid gap-4 sm:grid-cols-3">
                    <div class="grid gap-2">
                        <Label :for="fields.day.id">{{ $t('Day') }}</Label>
                        <NativeSelect
                            v-model="form.day"
                            v-bind="fields.day.inputAttrs(errors.day)"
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
                            $t('Start')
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
                        <Label :for="fields.endTime.id">{{ $t('End') }}</Label>
                        <Input
                            v-model="form.endTime"
                            v-bind="fields.endTime.inputAttrs(errors.endsAt)"
                            type="time"
                            step="900"
                        />
                        <p
                            :id="fields.endTime.hintId"
                            class="text-xs text-text-muted"
                        >
                            {{
                                $t(
                                    'An end before the start ends the next morning.',
                                )
                            }}
                        </p>
                        <InputError
                            :id="fields.endTime.errorId"
                            :message="errors.endsAt"
                        />
                    </div>
                </div>

                <div v-if="!canEditRoles" class="flex flex-col gap-2">
                    <h3 class="text-sm font-medium">{{ $t('Roles') }}</h3>
                    <ul v-if="form.roles.length > 0" class="text-sm">
                        <li
                            v-for="role in form.roles"
                            :key="role.id ?? role.name"
                        >
                            {{ role.name }} ·
                            {{
                                $t('badge role :role', {
                                    role: role.admissionRole,
                                })
                            }}
                            · ×{{ role.requiredHeadcount }}
                        </li>
                    </ul>
                    <p v-else class="text-sm text-text-muted">
                        {{ $t('This shift has no roles yet.') }}
                    </p>
                </div>

                <fieldset v-else class="flex flex-col gap-3">
                    <legend class="mb-2 text-sm font-medium">
                        {{ $t('Roles') }}
                    </legend>
                    <div
                        v-for="(role, index) in form.roles"
                        :key="role.id ?? `new-${index}`"
                        class="grid items-start gap-2 sm:grid-cols-[1fr_1fr_6rem_auto]"
                    >
                        <div class="grid gap-1">
                            <Label :for="roleField(index, 'name').id">
                                {{ $t('Role') }}
                            </Label>
                            <Input
                                v-model="role.name"
                                v-bind="
                                    roleField(index, 'name').inputAttrs(
                                        errors[`roles.${index}.name`],
                                    )
                                "
                                maxlength="80"
                            />
                            <InputError
                                :id="roleField(index, 'name').errorId"
                                :message="errors[`roles.${index}.name`]"
                            />
                        </div>
                        <div class="grid gap-1">
                            <Label :for="roleField(index, 'admissionRole').id">
                                {{ $t('Badge role') }}
                            </Label>
                            <Input
                                v-model="role.admissionRole"
                                v-bind="
                                    roleField(
                                        index,
                                        'admissionRole',
                                    ).inputAttrs(
                                        errors[`roles.${index}.admissionRole`],
                                    )
                                "
                                maxlength="40"
                            />
                            <InputError
                                :id="roleField(index, 'admissionRole').errorId"
                                :message="
                                    errors[`roles.${index}.admissionRole`]
                                "
                            />
                        </div>
                        <div class="grid gap-1">
                            <Label
                                :for="roleField(index, 'requiredHeadcount').id"
                            >
                                {{ $t('People') }}
                            </Label>
                            <Input
                                v-model.number="role.requiredHeadcount"
                                v-bind="
                                    roleField(
                                        index,
                                        'requiredHeadcount',
                                    ).inputAttrs(
                                        errors[
                                            `roles.${index}.requiredHeadcount`
                                        ],
                                    )
                                "
                                type="number"
                                min="0"
                                max="500"
                            />
                            <InputError
                                :id="
                                    roleField(index, 'requiredHeadcount')
                                        .errorId
                                "
                                :message="
                                    errors[`roles.${index}.requiredHeadcount`]
                                "
                            />
                        </div>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            class="mt-6"
                            :aria-label="
                                $t('Remove role :name', {
                                    name: role.name || String(index + 1),
                                })
                            "
                            @click="removeRole(index)"
                        >
                            <Trash2 class="size-4" aria-hidden="true" />
                        </Button>
                    </div>
                    <InputError
                        :id="fields.roles.errorId"
                        :message="errors.roles"
                    />
                    <div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            :aria-describedby="
                                fields.roles.describedBy(errors.roles)
                            "
                            @click="addRole"
                        >
                            <Plus class="size-4" aria-hidden="true" />
                            {{ $t('Add role') }}
                        </Button>
                    </div>
                </fieldset>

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
