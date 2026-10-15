<script setup lang="ts">
import { computed, ref } from 'vue';
import {
    Combobox,
    ComboboxContent,
    ComboboxEmpty,
    ComboboxInput,
    ComboboxItem,
} from '@/components/ui/combobox';
import { filterPlaces, groupByZone } from '../../lib/placement';
import type { PlaceOption } from '../../lib/placement';

/**
 * One place per combobox (#279): search by ref, label or zone, grouped by
 * zone. `disabledIds` are the places another row of the dialog already holds.
 * The picked place's id goes out through `v-model` ('' = none). Reused by the
 * reseat dialog.
 */
const props = defineProps<{
    id: string;
    modelValue: string;
    places: PlaceOption[];
    disabledIds?: Set<string>;
    invalid?: boolean;
}>();

const emit = defineEmits<{ 'update:modelValue': [placeId: string] }>();

const searchTerm = ref('');
const picked = computed(
    () => props.places.find((place) => place.id === props.modelValue) ?? null,
);
const groups = computed(() =>
    groupByZone(filterPlaces(props.places, searchTerm.value)),
);

function onPick(value: unknown): void {
    emit('update:modelValue', (value as PlaceOption | null)?.id ?? '');
}
</script>

<template>
    <Combobox
        v-model:search-term="searchTerm"
        :model-value="picked ?? undefined"
        by="id"
        ignore-filter
        :display-value="(place: PlaceOption) => place?.ref ?? ''"
        @update:model-value="onPick"
    >
        <ComboboxInput
            :id="props.id"
            :placeholder="$t('Search by seat or zone')"
            :aria-invalid="props.invalid ? 'true' : undefined"
            autocomplete="off"
        />
        <ComboboxContent>
            <ComboboxEmpty>{{ $t('No matching free seats') }}</ComboboxEmpty>
            <template v-for="group in groups" :key="group.zone ?? ''">
                <div
                    v-if="group.zone"
                    class="px-2 pt-2 pb-1 text-xs font-medium text-text-muted"
                    role="presentation"
                >
                    {{ group.zone }}
                </div>
                <ComboboxItem
                    v-for="place in group.places"
                    :key="place.id"
                    :value="place"
                    :text-value="place.ref"
                    :disabled="props.disabledIds?.has(place.id)"
                >
                    <span class="flex min-w-0 flex-col">
                        <span class="truncate">{{ place.ref }}</span>
                        <span
                            v-if="place.label !== place.ref"
                            class="truncate text-xs text-text-muted"
                            >{{ place.label }}</span
                        >
                    </span>
                    <span class="ml-auto text-xs text-text-muted">{{
                        place.category
                    }}</span>
                </ComboboxItem>
            </template>
        </ComboboxContent>
    </Combobox>
</template>
