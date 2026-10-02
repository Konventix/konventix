<script setup lang="ts">
import { ArrowDown, ArrowUp, Plus, X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { BlockEditorProps } from '@/types/blocks';
import { moveOne } from '../../../lib/reorder';
import type { GalleryChoice } from './useGalleryChoices';
import { useGalleryChoices } from './useGalleryChoices';

/**
 * Editor half of the "Galleries" block (#412): pick and order galleries of
 * the page's brand, or show the latest 1-12, optionally of one event. A draft
 * or restricted pick carries a badge, because it may show nothing to a
 * visitor (D-GAL-08).
 */
type Data = Konventix.Gallery.Data.Blocks.GalleriesBlockData;

const props = defineProps<BlockEditorProps<Data>>();
const emit = defineEmits<{ 'update:modelValue': [value: Data] }>();

function set<K extends keyof Data>(key: K, value: Data[K]): void {
    emit('update:modelValue', { ...props.modelValue, [key]: value });
}

const id = useId();
const { choices, loading, failed } = useGalleryChoices(
    () => props.context.brandId ?? null,
);

const byId = computed(
    () => new Map(choices.value.map((choice) => [choice.id, choice])),
);

const picked = computed<(GalleryChoice | { id: string; unknown: true })[]>(() =>
    props.modelValue.galleryIds.map(
        (galleryId) =>
            byId.value.get(galleryId) ?? { id: galleryId, unknown: true },
    ),
);

function nameOf(entry: (typeof picked.value)[number]): string {
    return 'unknown' in entry ? trans('Unknown gallery') : entry.name;
}

function badgeOf(entry: (typeof picked.value)[number]): string | null {
    if ('unknown' in entry) {
        return trans('Unknown');
    }

    if (entry.state === 'draft') {
        return trans('Draft — not shown');
    }

    if (entry.visibility === 'members') {
        return trans('Members only');
    }

    return entry.visibility === 'event'
        ? trans('Event participants only')
        : null;
}

const addable = computed(() =>
    choices.value.filter(
        (choice) => !props.modelValue.galleryIds.includes(choice.id),
    ),
);

const events = computed(() =>
    props.context.events.filter(
        (event) => event.brandId === props.context.brandId,
    ),
);

const idsError = computed(
    () =>
        Object.entries(props.errors).find(([key]) =>
            key.startsWith('galleryIds'),
        )?.[1],
);

const addChoice = ref('');

function add(): void {
    if (addChoice.value === '') {
        return;
    }

    set('galleryIds', [...props.modelValue.galleryIds, addChoice.value]);
    addChoice.value = '';
}

function move(galleryId: string, delta: -1 | 1): void {
    set('galleryIds', moveOne(props.modelValue.galleryIds, galleryId, delta));
}
</script>

<template>
    <div class="grid gap-4">
        <fieldset class="grid gap-2">
            <legend class="text-sm font-medium text-text">
                {{ $t('Which galleries') }}
            </legend>
            <label class="flex items-center gap-2 text-sm">
                <input
                    type="radio"
                    :name="`${id}-mode`"
                    value="pick"
                    :checked="props.modelValue.mode === 'pick'"
                    @change="set('mode', 'pick')"
                />
                {{ $t('Pick galleries') }}
            </label>
            <label class="flex items-center gap-2 text-sm">
                <input
                    type="radio"
                    :name="`${id}-mode`"
                    value="latest"
                    :checked="props.modelValue.mode === 'latest'"
                    @change="set('mode', 'latest')"
                />
                {{ $t('Latest galleries') }}
            </label>
            <InputError :message="props.errors.mode" />
        </fieldset>

        <template v-if="props.modelValue.mode === 'latest'">
            <div class="grid gap-2">
                <Label :for="`${id}-latest`">{{ $t('How many (1-12)') }}</Label>
                <Input
                    :id="`${id}-latest`"
                    type="number"
                    min="1"
                    max="12"
                    :model-value="props.modelValue.latest"
                    @update:model-value="
                        (v) =>
                            set(
                                'latest',
                                Math.min(12, Math.max(1, Number(v) || 1)),
                            )
                    "
                />
                <InputError :message="props.errors.latest" />
            </div>
            <div class="grid gap-2">
                <Label :for="`${id}-event`">{{ $t('Only of event') }}</Label>
                <select
                    :id="`${id}-event`"
                    class="rounded-controls edge-controls bg-surface px-3 py-2 text-sm"
                    :value="props.modelValue.eventId ?? ''"
                    @change="
                        set(
                            'eventId',
                            ($event.target as HTMLSelectElement).value || null,
                        )
                    "
                >
                    <option value="">{{ $t('Any event') }}</option>
                    <option
                        v-for="event in events"
                        :key="event.id"
                        :value="event.id"
                    >
                        {{ event.name }}
                    </option>
                </select>
                <InputError :message="props.errors.eventId" />
            </div>
        </template>

        <div v-else class="grid gap-2">
            <span class="text-sm font-medium text-text">
                {{ $t('Picked galleries') }}
            </span>
            <p v-if="loading" class="text-sm text-text-muted">
                {{ $t('Loading…') }}
            </p>
            <p v-else-if="failed" class="text-sm text-danger">
                {{ $t('The galleries could not be loaded.') }}
            </p>
            <p v-else-if="choices.length === 0" class="text-sm text-text-muted">
                {{ $t('This brand has no galleries yet.') }}
            </p>

            <ol v-if="picked.length > 0" class="flex flex-col gap-2">
                <li
                    v-for="(entry, index) in picked"
                    :key="entry.id"
                    class="flex items-center gap-2 rounded-controls edge-controls px-3 py-2"
                >
                    <span class="flex-1 text-sm text-text">{{
                        nameOf(entry)
                    }}</span>
                    <span
                        v-if="badgeOf(entry)"
                        class="rounded-controls-pill bg-surface-muted px-2 py-0.5 text-xs text-text-muted"
                        >{{ badgeOf(entry) }}</span
                    >
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :disabled="index === 0"
                        :aria-label="
                            $t('Move :name up', { name: nameOf(entry) })
                        "
                        @click="move(entry.id, -1)"
                    >
                        <ArrowUp class="size-4" />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :disabled="index === picked.length - 1"
                        :aria-label="
                            $t('Move :name down', { name: nameOf(entry) })
                        "
                        @click="move(entry.id, 1)"
                    >
                        <ArrowDown class="size-4" />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :aria-label="
                            $t('Remove :name', { name: nameOf(entry) })
                        "
                        @click="
                            set(
                                'galleryIds',
                                props.modelValue.galleryIds.filter(
                                    (galleryId) => galleryId !== entry.id,
                                ),
                            )
                        "
                    >
                        <X class="size-4" />
                    </Button>
                </li>
            </ol>

            <div v-if="addable.length > 0" class="flex items-center gap-2">
                <select
                    v-model="addChoice"
                    :aria-label="$t('Choose a gallery')"
                    class="flex-1 rounded-controls edge-controls bg-surface px-3 py-2 text-sm"
                >
                    <option value="">{{ $t('Choose a gallery') }}</option>
                    <option
                        v-for="choice in addable"
                        :key="choice.id"
                        :value="choice.id"
                    >
                        {{ choice.name }}
                    </option>
                </select>
                <Button
                    type="button"
                    variant="secondary"
                    size="sm"
                    :disabled="addChoice === ''"
                    @click="add"
                >
                    <Plus class="size-4" />
                    {{ $t('Add') }}
                </Button>
            </div>
            <InputError :message="idsError" />
        </div>
    </div>
</template>
