<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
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
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { store, update } from '@/routes/admin/events/staffing/teams';

type Team = Konventix.Staffing.Data.RosterTeamData;

/**
 * Create and edit one team (design §4.2): name, an area tag, and whether
 * self-service sign-ups need a lead's confirmation (D-STF-01). A name the
 * event already has is refused under `name`.
 */
const props = defineProps<{
    open: boolean;
    /** Null creates a team. */
    team: Team | null;
    eventId: string;
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const form = useForm<{
    name: string;
    area: string;
    requiresApproval: boolean;
}>({ name: '', area: '', requiresApproval: false });

useUnsavedChanges(() => props.open && form.isDirty);

const formRoot = ref<HTMLFormElement | null>(null);
const scope = computed(() => `team-editor-${props.team?.id ?? 'new'}`);
const nameField = computed(() => useFormField('name', { scope: scope.value }));
const areaField = computed(() =>
    useFormField('area', { scope: scope.value, hint: true }),
);
const approvalField = computed(() =>
    useFormField('requiresApproval', { scope: scope.value, hint: true }),
);

watch(
    () => props.open,
    (open) => {
        form.clearErrors();

        if (!open) {
            return;
        }

        form.defaults({
            name: props.team?.name ?? '',
            area: props.team?.area ?? '',
            requiresApproval: props.team?.requiresApproval ?? false,
        });
        form.reset();
    },
    { immediate: true },
);

function submit(): void {
    const payload = form.transform((data) => ({
        name: data.name,
        area: data.area.trim() === '' ? null : data.area.trim(),
        requiresApproval: data.requiresApproval,
    }));
    const options = {
        preserveScroll: true,
        onSuccess: () => emit('update:open', false),
        onError: () => void focusFirstInvalid(formRoot.value),
    };

    if (props.team) {
        payload.put(
            update({ event: props.eventId, team: props.team.id }).url,
            options,
        );
    } else {
        payload.post(store(props.eventId).url, options);
    }
}
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(value: boolean) => emit('update:open', value)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>
                    {{ team ? $t('Edit team') : $t('New team') }}
                </DialogTitle>
                <DialogDescription>
                    {{ $t('A team groups the shifts of one area of work.') }}
                </DialogDescription>
            </DialogHeader>
            <form
                ref="formRoot"
                class="flex flex-col gap-4"
                novalidate
                @submit.prevent="submit"
            >
                <div class="grid gap-2">
                    <Label :for="nameField.id">{{ $t('Name') }}</Label>
                    <Input
                        v-model="form.name"
                        v-bind="nameField.inputAttrs(form.errors.name)"
                        maxlength="80"
                    />
                    <InputError
                        :id="nameField.errorId"
                        :message="form.errors.name"
                    />
                </div>
                <div class="grid gap-2">
                    <Label :for="areaField.id">{{ $t('Area') }}</Label>
                    <Input
                        v-model="form.area"
                        v-bind="areaField.inputAttrs(form.errors.area)"
                        maxlength="40"
                    />
                    <p :id="areaField.hintId" class="text-xs text-text-muted">
                        {{ $t('Optional, for example “front” or “stage”.') }}
                    </p>
                    <InputError
                        :id="areaField.errorId"
                        :message="form.errors.area"
                    />
                </div>
                <div class="grid gap-1">
                    <label
                        :for="approvalField.id"
                        class="flex items-center gap-2 text-sm font-medium"
                    >
                        <input
                            v-model="form.requiresApproval"
                            v-bind="
                                approvalField.inputAttrs(
                                    form.errors.requiresApproval,
                                )
                            "
                            type="checkbox"
                        />
                        {{ $t('Sign-ups need a lead’s confirmation') }}
                    </label>
                    <p
                        :id="approvalField.hintId"
                        class="text-xs text-text-muted"
                    >
                        {{
                            $t(
                                'Helpers then request a slot instead of taking it.',
                            )
                        }}
                    </p>
                    <InputError
                        :id="approvalField.errorId"
                        :message="form.errors.requiresApproval"
                    />
                </div>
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
                        {{ team ? $t('Save team') : $t('Create team') }}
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
