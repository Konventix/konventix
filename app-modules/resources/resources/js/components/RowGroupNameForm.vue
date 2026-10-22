<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';

/**
 * The group name of a row ticket's row (ADR-0090, D-RES-14), one field: the
 * clan or team the buyer shows on the seat plan, up to `maxLength` characters,
 * plain text. Used on the buyer's own page (`RowGroupNameSlot`) and, for an
 * organiser, in the plan view's details (`PlanPlaceDetails`) — both put the
 * name with a `PUT` to the `url` they are given and the server decides: the
 * limit, the characters it refuses and, for the buyer, that the event has not
 * started (`Actions\SetRowGroupName`).
 *
 * The hint says the name is public on the seat plan — where the event shows
 * names (ADR-0089) — so nobody types something private. An empty field clears
 * the name. Without `canEdit` the name is shown as text and nothing can be
 * changed (the event has started: only the organisers can now). The form wiring
 * is `useFormField` (`aria-invalid` and the error linked to the field, focus on
 * a refusal); `scope` keeps two forms on one page apart.
 */
const props = defineProps<{
    /** Where the `PUT` goes (a Wayfinder URL, never built here). */
    url: string;
    groupName: string | null;
    maxLength: number;
    canEdit: boolean;
    /** Keeps two forms on one page apart. */
    scope: string;
    /** The sentence under the field. */
    hint?: string;
}>();

const emit = defineEmits<{ saved: [] }>();

const form = useForm({ groupName: props.groupName ?? '' });
const field = useFormField('groupName', { scope: props.scope, hint: true });
const root = ref<HTMLFormElement | null>(null);

// A refreshed name (the page reloaded, the plan's poll) replaces the field
// unless the person is in the middle of typing a different one.
watch(
    () => props.groupName,
    (next) => {
        if (!form.isDirty) {
            form.defaults({ groupName: next ?? '' }).reset();
        }
    },
);

function submit(): void {
    form.put(props.url, {
        preserveScroll: true,
        onSuccess: () => {
            form.defaults({ groupName: form.groupName.trim() }).reset();
            emit('saved');
        },
        onError: () => void focusFirstInvalid(root.value),
    });
}
</script>

<template>
    <p
        v-if="!canEdit"
        class="text-sm text-text"
        data-test="row-group-name-readonly"
    >
        <span class="text-text-muted">{{ $t('Group name') }}:</span>
        {{ props.groupName ?? $t('No group name') }}
    </p>

    <form
        v-else
        ref="root"
        class="flex flex-col gap-2"
        novalidate
        data-test="row-group-name-form"
        @submit.prevent="submit"
    >
        <Label :for="field.id">{{ $t('Group name') }}</Label>
        <div class="flex flex-wrap items-start gap-2">
            <Input
                v-model="form.groupName"
                v-bind="field.inputAttrs(form.errors.groupName)"
                :aria-describedby="field.describedBy(form.errors.groupName)"
                :maxlength="props.maxLength"
                autocomplete="off"
                class="max-w-xs"
            />
            <Button type="submit" :disabled="form.processing || !form.isDirty">
                {{ $t('Save group name') }}
            </Button>
        </div>
        <p :id="field.hintId" class="text-xs text-text-muted">
            {{
                props.hint ??
                $t(
                    'Plain text, up to :count characters. Shown on the public seat plan where the event shows names. Leave it empty to remove it.',
                    { count: String(props.maxLength) },
                )
            }}
        </p>
        <InputError :id="field.errorId" :message="form.errors.groupName" />
    </form>
</template>
