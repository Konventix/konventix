<script setup lang="ts">
import { useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { BlockEditorProps } from '@/types/blocks';
import { useGalleryChoices } from './useGalleryChoices';

/**
 * Editor half of the "Gallery slider" block (#412): one gallery of the page's
 * brand plus autoplay, interval (3-20 s), captions and the gallery link. A
 * draft or restricted pick may show nothing to a visitor (D-GAL-08).
 */
type Data = Konventix.Gallery.Data.Blocks.GallerySliderBlockData;

const props = defineProps<BlockEditorProps<Data>>();
const emit = defineEmits<{ 'update:modelValue': [value: Data] }>();

function set<K extends keyof Data>(key: K, value: Data[K]): void {
    emit('update:modelValue', { ...props.modelValue, [key]: value });
}

const id = useId();
const { choices, loading, failed } = useGalleryChoices(
    () => props.context.brandId ?? null,
);
</script>

<template>
    <div class="grid gap-4">
        <div class="grid gap-2">
            <Label :for="`${id}-gallery`">{{ $t('Gallery') }}</Label>
            <select
                :id="`${id}-gallery`"
                class="rounded-controls edge-controls bg-surface px-3 py-2 text-sm"
                :value="props.modelValue.galleryId"
                @change="
                    set('galleryId', ($event.target as HTMLSelectElement).value)
                "
            >
                <option value="">{{ $t('Choose a gallery') }}</option>
                <option
                    v-for="choice in choices"
                    :key="choice.id"
                    :value="choice.id"
                >
                    {{ choice.name }}
                    <template v-if="choice.state === 'draft'">
                        ({{ $t('Draft — not shown') }})
                    </template>
                    <template v-else-if="choice.visibility === 'members'">
                        ({{ $t('Members only') }})
                    </template>
                    <template v-else-if="choice.visibility === 'event'">
                        ({{ $t('Event participants only') }})
                    </template>
                </option>
            </select>
            <p v-if="loading" class="text-sm text-text-muted">
                {{ $t('Loading…') }}
            </p>
            <p v-else-if="failed" class="text-sm text-danger">
                {{ $t('The galleries could not be loaded.') }}
            </p>
            <p v-else-if="choices.length === 0" class="text-sm text-text-muted">
                {{ $t('This brand has no galleries yet.') }}
            </p>
            <InputError :message="props.errors.galleryId" />
        </div>

        <label class="flex items-center gap-2 text-sm">
            <input
                type="checkbox"
                :checked="props.modelValue.autoplay"
                @change="
                    set('autoplay', ($event.target as HTMLInputElement).checked)
                "
            />
            {{ $t('Autoplay') }}
        </label>

        <div v-if="props.modelValue.autoplay" class="grid gap-2">
            <Label :for="`${id}-interval`">{{ $t('Seconds per image') }}</Label>
            <Input
                :id="`${id}-interval`"
                type="number"
                min="3"
                max="20"
                :model-value="props.modelValue.intervalSeconds"
                @update:model-value="
                    (v) =>
                        set(
                            'intervalSeconds',
                            Math.min(20, Math.max(3, Number(v) || 3)),
                        )
                "
            />
            <p class="text-sm text-text-muted">
                {{ $t('Between 3 and 20 seconds.') }}
            </p>
            <InputError :message="props.errors.intervalSeconds" />
        </div>

        <label class="flex items-center gap-2 text-sm">
            <input
                type="checkbox"
                :checked="props.modelValue.showCaptions"
                @change="
                    set(
                        'showCaptions',
                        ($event.target as HTMLInputElement).checked,
                    )
                "
            />
            {{ $t('Show captions') }}
        </label>
        <label class="flex items-center gap-2 text-sm">
            <input
                type="checkbox"
                :checked="props.modelValue.showGalleryLink"
                @change="
                    set(
                        'showGalleryLink',
                        ($event.target as HTMLInputElement).checked,
                    )
                "
            />
            {{ $t('Link to the gallery') }}
        </label>
    </div>
</template>
