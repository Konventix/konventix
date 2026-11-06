<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { toInstant, toLocalDateTimeInput } from '@/lib/datetime';
import {
    store as storeItemRoute,
    update as updateItemRoute,
} from '@/routes/admin/events/agenda/items';
import AgendaItemList from './AgendaItemList.vue';
import CompetitionPauseField from './CompetitionPauseField.vue';
/**
 * The items card: the list and the one form that adds or edits an item. An
 * item is saved one at a time (design §7), because publishing and calling off
 * are separate acts and a `state` field on a form would emit neither.
 *
 * **The two times may each be left empty.** D-AGD-04 allows three shapes —
 * both ends, a start only ("Einlass ab 12:00"), an end only ("bis 08:00") —
 * and only "neither" is refused, by the check constraint and by
 * `AgendaItemData`'s rules.
 */
type ItemRow = Konventix.Agenda.Data.AgendaEditorItemData;

const props = defineProps<{
    eventId: string;
    items: ItemRow[];
    tracks: Konventix.Agenda.Data.TrackData[];
    locations: Konventix.Agenda.Data.LocationData[];
}>();

/** One form for "add" and for "edit"; `editingId` says which. */
const editingId = ref<string | null>(null);

const itemForm = useForm({
    title: '',
    description: null as string | null,
    trackId: null as string | null,
    locationId: null as string | null,
    locationNote: null as string | null,
    speaker: null as string | null,
    startsAt: '',
    endsAt: '',
    competitionPause: null as string | null,
    competitionPauseFactor: null as number | null,
});

// The wire shape is `AgendaItemData`: the two wall clocks the operator
// typed become instants here, in the browser, which is the only place that
// knows which zone they were typed in (`.ai/rules/js.md`). An empty field
// resolves to null, which is how "ab 12:00" and "bis 08:00" are posted.
itemForm.transform((data) => ({
    id: editingId.value,
    title: data.title,
    description: data.description,
    trackId: data.trackId,
    locationId: data.locationId,
    locationNote: data.locationNote,
    speaker: data.speaker,
    startsAt: toInstant(data.startsAt),
    endsAt: toInstant(data.endsAt),
    competitionPause: data.competitionPause,
    competitionPauseFactor: data.competitionPauseFactor,
}));

function resetItemForm(): void {
    editingId.value = null;
    itemForm.reset();
    itemForm.clearErrors();
}

function editItem(item: ItemRow): void {
    editingId.value = item.id;
    itemForm.clearErrors();
    itemForm.title = item.title;
    itemForm.description = item.description;
    itemForm.trackId = item.trackId;
    itemForm.locationId = item.locationId;
    itemForm.locationNote = item.locationNote;
    itemForm.speaker = item.speaker;
    itemForm.startsAt = toLocalDateTimeInput(item.startsAt);
    itemForm.endsAt = toLocalDateTimeInput(item.endsAt);
    itemForm.competitionPause = item.competitionPause;
    itemForm.competitionPauseFactor = item.competitionPauseFactor;
}

function submitItem(): void {
    const id = editingId.value;

    if (id === null) {
        itemForm.post(storeItemRoute(props.eventId).url, {
            preserveScroll: true,
            onSuccess: resetItemForm,
        });

        return;
    }

    itemForm.put(updateItemRoute([props.eventId, id]).url, {
        preserveScroll: true,
        onSuccess: resetItemForm,
    });
}

// ADR-0038: the item form is stateful too; the tracks and locations form
// above asks the guard for itself.
useUnsavedChanges(() => itemForm.isDirty);
</script>

<template>
    <Card class="border-border bg-surface">
        <CardHeader
            ><CardTitle>{{ $t('Items') }}</CardTitle></CardHeader
        >
        <CardContent class="flex flex-col gap-6">
            <AgendaItemList
                :event-id="eventId"
                :items="items"
                :tracks="tracks"
                :locations="locations"
                @edit="editItem"
            />

            <form
                class="flex flex-col gap-4 border-t border-border pt-4"
                @submit.prevent="submitItem"
            >
                <h3 class="text-sm font-semibold text-text">
                    {{ editingId === null ? $t('New item') : $t('Edit item') }}
                </h3>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="grid gap-2 sm:col-span-2">
                        <Label for="item-title">{{ $t('Title') }}</Label>
                        <Input id="item-title" v-model="itemForm.title" />
                        <InputError :message="itemForm.errors.title" />
                    </div>
                    <div class="grid gap-2 sm:col-span-2">
                        <Label for="item-description">{{
                            $t('Description')
                        }}</Label>
                        <Input
                            id="item-description"
                            :model-value="itemForm.description ?? ''"
                            @update:model-value="
                                itemForm.description = String($event) || null
                            "
                        />
                        <InputError :message="itemForm.errors.description" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="item-speaker">{{ $t('Speaker') }}</Label>
                        <Input
                            id="item-speaker"
                            :model-value="itemForm.speaker ?? ''"
                            @update:model-value="
                                itemForm.speaker = String($event) || null
                            "
                        />
                        <InputError :message="itemForm.errors.speaker" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="item-track">{{ $t('Track') }}</Label>
                        <NativeSelect
                            id="item-track"
                            :value="itemForm.trackId ?? ''"
                            @change="
                                itemForm.trackId =
                                    ($event.target as HTMLSelectElement)
                                        .value || null
                            "
                        >
                            <option value="">{{ $t('No track') }}</option>
                            <option
                                v-for="track in tracks"
                                :key="track.id ?? track.name"
                                :value="track.id ?? ''"
                            >
                                {{ track.name }}
                            </option>
                        </NativeSelect>
                        <InputError :message="itemForm.errors.trackId" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="item-location">{{ $t('Location') }}</Label>
                        <NativeSelect
                            id="item-location"
                            :value="itemForm.locationId ?? ''"
                            @change="
                                itemForm.locationId =
                                    ($event.target as HTMLSelectElement)
                                        .value || null
                            "
                        >
                            <option value="">
                                {{ $t('No location') }}
                            </option>
                            <option
                                v-for="location in locations"
                                :key="location.id ?? location.name"
                                :value="location.id ?? ''"
                            >
                                {{ location.name }}
                            </option>
                        </NativeSelect>
                        <InputError :message="itemForm.errors.locationId" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="item-location-note">
                            {{ $t('Location note (free text)') }}
                        </Label>
                        <Input
                            id="item-location-note"
                            :model-value="itemForm.locationNote ?? ''"
                            @update:model-value="
                                itemForm.locationNote = String($event) || null
                            "
                        />
                        <InputError :message="itemForm.errors.locationNote" />
                    </div>
                    <DateTimeField
                        id="item-starts-at"
                        v-model="itemForm.startsAt"
                        :label="$t('Starts')"
                        :hint="
                            $t(
                                'Leave empty for an item that only says when it ends.',
                            )
                        "
                        :error="itemForm.errors.startsAt"
                    />
                    <DateTimeField
                        id="item-ends-at"
                        v-model="itemForm.endsAt"
                        :label="$t('Ends')"
                        :hint="
                            $t(
                                'Leave empty for an open-ended item (“from 12:00”).',
                            )
                        "
                        :error="itemForm.errors.endsAt"
                    />
                </div>

                <CompetitionPauseField
                    v-model:flag="itemForm.competitionPause"
                    v-model:factor="itemForm.competitionPauseFactor"
                    :flag-error="itemForm.errors.competitionPause"
                    :factor-error="itemForm.errors.competitionPauseFactor"
                />

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="itemForm.processing">
                        {{
                            editingId === null
                                ? $t('Add item')
                                : $t('Save item')
                        }}
                    </Button>
                    <Button
                        v-if="editingId !== null"
                        type="button"
                        variant="ghost"
                        size="sm"
                        @click="resetItemForm"
                    >
                        {{ $t('Cancel editing') }}
                    </Button>
                    <span
                        v-if="itemForm.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>

                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'A new item starts as a draft — the public programme shows it only once it is published. Calling it off keeps it there, struck through, with its reason.',
                        )
                    }}
                </p>
            </form>
        </CardContent>
    </Card>
</template>
