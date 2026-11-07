<script setup lang="ts">
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    formatDateTime,
    toInstant,
    toLocalDateTimeInput,
} from '@/lib/datetime';
import {
    destroy as destroyPause,
    store as storePause,
    update as updatePause,
} from '@/routes/admin/competition-pauses';
import { edit as agendaEdit } from '@/routes/admin/events/agenda';

/**
 * The pause editor (board design §7.3): hand-entered pauses can be added,
 * edited and deleted; a pause projected from a flagged programme item shows
 * the item and a link to the programme editor instead (§8.2).
 */
type Pause = Konventix.Competition.Data.BoardPauseData;
// local-type: the pause form's own fields (strings from the inputs); form state, not the stored pause.
type PauseFormData = {
    label: string;
    startsAt: string;
    endsAt: string;
    kind: 'stop' | 'slow';
    slowFactor: number | null;
};

const open = defineModel<boolean>('open', { required: true });
const props = defineProps<{
    pauses: Pause[];
    eventId: string;
    canManage: boolean;
}>();

const page = usePage();

// A refused pause write (ruling 17: "pause writes refuse when the event is
// concluded/cancelled/archived") comes back on `desk` — the same key
// `Desk.vue` reads — not as a field error on this form.
const deskError = computed(
    () => (page.props.errors as Record<string, string | undefined>).desk,
);

const editing = ref<string | null>(null);
const form = useForm<PauseFormData>({
    label: '',
    startsAt: '',
    endsAt: '',
    kind: 'stop',
    slowFactor: 0.3,
});

useUnsavedChanges(() => form.isDirty);

function edit(pause: Pause): void {
    editing.value = pause.id;
    form.defaults({
        label: pause.label,
        startsAt: toLocalDateTimeInput(pause.startsAt),
        endsAt: toLocalDateTimeInput(pause.endsAt),
        kind: pause.kind,
        slowFactor: pause.slowFactor,
    });
    form.reset();
}

function submit(): void {
    const payload = (data: PauseFormData) => ({
        ...data,
        startsAt: toInstant(data.startsAt),
        endsAt: toInstant(data.endsAt),
        slowFactor: data.kind === 'slow' ? data.slowFactor : null,
    });

    const done = {
        preserveScroll: true,
        onSuccess: () => {
            editing.value = null;
            form.reset();
        },
    };

    if (editing.value === null) {
        form.transform((data) => ({
            event: props.eventId,
            ...payload(data),
        })).post(storePause().url, done);
    } else {
        form.transform(payload).put(updatePause(editing.value).url, done);
    }
}

function remove(pause: Pause): void {
    router.delete(destroyPause(pause.id).url, { preserveScroll: true });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-w-3xl">
            <DialogHeader>
                <DialogTitle>{{ $t('Pauses') }}</DialogTitle>
            </DialogHeader>

            <InputError :message="deskError" role="alert" />

            <ul class="flex flex-col gap-2 text-sm">
                <li
                    v-for="pause in props.pauses"
                    :key="pause.id"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border p-2"
                >
                    <span>
                        <strong>{{ pause.label }}</strong> ·
                        {{
                            pause.kind === 'stop'
                                ? $t('Stops tournaments')
                                : $t('Slows tournaments')
                        }}
                        <template v-if="pause.kind === 'slow'"
                            >({{ pause.slowFactor }})</template
                        >
                        · {{ formatDateTime(pause.startsAt) }} –
                        {{ formatDateTime(pause.endsAt) }}
                    </span>
                    <Link
                        v-if="pause.agendaItemId"
                        :href="agendaEdit(props.eventId).url"
                        class="underline underline-offset-4"
                    >
                        {{ $t('From the programme — edit it there') }}
                    </Link>
                    <span v-else-if="props.canManage" class="flex gap-1">
                        <Button
                            size="sm"
                            variant="outline"
                            @click="edit(pause)"
                            >{{ $t('Edit') }}</Button
                        >
                        <Button
                            size="sm"
                            variant="outline"
                            @click="remove(pause)"
                            >{{ $t('Delete') }}</Button
                        >
                    </span>
                </li>
            </ul>

            <form
                v-if="props.canManage"
                class="grid gap-3 md:grid-cols-2"
                novalidate
                @submit.prevent="submit"
            >
                <div class="flex flex-col gap-1">
                    <Label for="pause-label">{{ $t('Label') }}</Label>
                    <Input id="pause-label" v-model="form.label" />
                    <InputError :message="form.errors.label" />
                </div>
                <div class="flex flex-col gap-1">
                    <Label for="pause-kind">{{ $t('What it does') }}</Label>
                    <NativeSelect
                        id="pause-kind"
                        v-model="form.kind"
                        class="h-8 px-2"
                    >
                        <option value="stop">
                            {{ $t('Stops tournaments') }}
                        </option>
                        <option value="slow">
                            {{ $t('Slows tournaments') }}
                        </option>
                    </NativeSelect>
                </div>
                <DateTimeField
                    id="pause-starts"
                    v-model="form.startsAt"
                    :label="$t('Starts')"
                    :error="form.errors.startsAt"
                    required
                />
                <DateTimeField
                    id="pause-ends"
                    v-model="form.endsAt"
                    :label="$t('Ends')"
                    :error="form.errors.endsAt"
                    required
                />
                <div v-if="form.kind === 'slow'" class="flex flex-col gap-1">
                    <Label for="pause-factor">{{
                        $t('Pace (0.05–0.95)')
                    }}</Label>
                    <Input
                        id="pause-factor"
                        v-model.number="form.slowFactor"
                        type="number"
                        step="0.05"
                        min="0.05"
                        max="0.95"
                    />
                    <InputError :message="form.errors.slowFactor" />
                </div>
                <div class="flex items-center justify-end gap-3 md:col-span-2">
                    <span
                        v-if="form.isDirty"
                        class="text-sm text-warning"
                        role="status"
                        >{{ $t('Unsaved changes') }}</span
                    >
                    <Button type="submit" :disabled="form.processing">{{
                        editing === null ? $t('Add pause') : $t('Save pause')
                    }}</Button>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
