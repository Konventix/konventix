<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import type { BlockEditorProps } from '@/types/blocks';
import { useSponsorChoices } from './useSponsorChoices';

/**
 * Editor half of the "Sponsor Hero" block (event sponsors design D-SPO-07):
 * one sponsor of the page's brand, an optional headline (the sponsor's name
 * when empty) and an optional Markdown text (the sponsor's description when
 * empty). An inactive sponsor hides the block; the editor says so.
 */
type Data = Konventix.Sponsoring.Data.Blocks.SponsorHeroBlockData;

const props = defineProps<BlockEditorProps<Data>>();
const emit = defineEmits<{ 'update:modelValue': [value: Data] }>();

function set<K extends keyof Data>(key: K, value: Data[K]): void {
    emit('update:modelValue', { ...props.modelValue, [key]: value });
}

const id = useId();
const { choices, loading, failed } = useSponsorChoices(
    () => props.context.brandId ?? null,
);

const current = computed(
    () =>
        choices.value.find(
            (choice) => choice.id === props.modelValue.sponsorId,
        ) ?? null,
);

// The block holds an id the list does not show (deleted since, or the list
// failed to load, or there is no brand): keep it visible instead of posing as
// an empty choice.
const unknownStored = computed(
    () =>
        props.modelValue.sponsorId !== '' &&
        current.value === null &&
        !loading.value,
);

function choiceLabel(choice: { name: string; active: boolean }): string {
    return choice.active
        ? choice.name
        : `${choice.name} (${trans('Inactive')})`;
}
</script>

<template>
    <div class="grid gap-4">
        <div class="grid gap-2">
            <Label :for="`${id}-sponsor`">{{ $t('Sponsor to present') }}</Label>
            <select
                :id="`${id}-sponsor`"
                class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                :value="props.modelValue.sponsorId"
                @change="
                    set('sponsorId', ($event.target as HTMLSelectElement).value)
                "
            >
                <option value="">{{ $t('Choose a sponsor') }}</option>
                <option v-if="unknownStored" :value="props.modelValue.sponsorId">
                    {{ $t('Unknown sponsor') }}
                </option>
                <option
                    v-for="choice in choices"
                    :key="choice.id"
                    :value="choice.id"
                >
                    {{ choiceLabel(choice) }}
                </option>
            </select>
            <p v-if="loading" class="text-sm text-text-muted">
                {{ $t('Loading…') }}
            </p>
            <p v-else-if="failed" class="text-sm text-danger">
                {{ $t('The sponsors could not be loaded.') }}
            </p>
            <p v-else-if="choices.length === 0" class="text-sm text-text-muted">
                {{ $t('This brand has no sponsors yet.') }}
            </p>
            <p
                v-if="unknownStored && !failed"
                role="status"
                class="text-sm text-warning"
            >
                {{
                    $t(
                        'The chosen sponsor no longer exists, so the block shows nothing.',
                    )
                }}
            </p>
            <p
                v-if="current && !current.active"
                role="status"
                class="text-sm text-warning"
            >
                {{
                    $t('This sponsor is inactive, so the block shows nothing.')
                }}
            </p>
            <InputError :message="props.errors.sponsorId" />
        </div>

        <div class="grid gap-2">
            <Label :for="`${id}-headline`">{{
                $t('Heading (optional)')
            }}</Label>
            <Input
                :id="`${id}-headline`"
                :model-value="props.modelValue.headline ?? ''"
                :placeholder="$t('Defaults to the sponsor’s name')"
                @update:model-value="(v) => set('headline', String(v) || null)"
            />
            <InputError :message="props.errors.headline" />
        </div>

        <div class="grid gap-2">
            <Label :for="`${id}-text`">{{
                $t('Text (optional, Markdown)')
            }}</Label>
            <Textarea
                :id="`${id}-text`"
                :model-value="props.modelValue.text ?? ''"
                rows="4"
                :aria-describedby="`${id}-text-hint`"
                @update:model-value="(v) => set('text', String(v) || null)"
            />
            <p :id="`${id}-text-hint`" class="text-xs text-text-muted">
                {{
                    $t('Without text, the sponsor’s own description is shown.')
                }}
            </p>
            <InputError :message="props.errors.text" />
        </div>
    </div>
</template>
