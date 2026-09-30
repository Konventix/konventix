<script setup lang="ts">
import { ArrowDown, ArrowUp, Plus, X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { BlockEditorProps } from '@/types/blocks';
import { moveDown, moveUp, withId, withoutId } from '../../../lib/order';
import SponsorOptionRow from '../../SponsorOptionRow.vue';
import { useSponsorChoices } from './useSponsorChoices';

/**
 * Editor half of the "Sponsors" block (event sponsors design §5): pick and
 * order sponsors of the page's brand, an optional heading, a logo size. A
 * block has no event, so it shows active sponsors only (D-SPO-04); an
 * inactive pick carries a badge, and the editor says so when none of the
 * picks is active.
 */
type Data = Konventix.Sponsoring.Data.Blocks.SponsorsBlockData;
type Option = Konventix.Sponsoring.Data.SponsorOptionData;

const props = defineProps<BlockEditorProps<Data>>();
const emit = defineEmits<{ 'update:modelValue': [value: Data] }>();

function set<K extends keyof Data>(key: K, value: Data[K]): void {
    emit('update:modelValue', { ...props.modelValue, [key]: value });
}

const id = useId();
const { choices, loading, failed } = useSponsorChoices(
    () => props.context.brandId ?? null,
);

const byId = computed(
    () => new Map(choices.value.map((choice) => [choice.id, choice])),
);

/**
 * The picks in order. An id the brand's list does not know (deleted since,
 * or the list failed to load) stays removable and movable, as an unnamed
 * inactive row.
 */
const picked = computed<Option[]>(() =>
    props.modelValue.sponsorIds.map(
        (sponsorId) =>
            byId.value.get(sponsorId) ?? {
                id: sponsorId,
                name: trans('Unknown sponsor'),
                active: false,
                logoUrl: null,
            },
    ),
);

const addable = computed(() =>
    choices.value.filter(
        (choice) => !props.modelValue.sponsorIds.includes(choice.id),
    ),
);

const noneActive = computed(
    () =>
        !loading.value &&
        picked.value.length > 0 &&
        picked.value.every((option) => !option.active),
);

const idsError = computed(
    () =>
        Object.entries(props.errors).find(([key]) =>
            key.startsWith('sponsorIds'),
        )?.[1],
);

const addChoice = ref('');

function add(): void {
    if (addChoice.value === '') {
        return;
    }

    set('sponsorIds', withId(props.modelValue.sponsorIds, addChoice.value));
    addChoice.value = '';
}
</script>

<template>
    <div class="grid gap-4">
        <div class="grid gap-2">
            <Label :for="`${id}-heading`">{{ $t('Heading (optional)') }}</Label>
            <Input
                :id="`${id}-heading`"
                :model-value="props.modelValue.heading ?? ''"
                @update:model-value="(v) => set('heading', String(v) || null)"
            />
            <InputError :message="props.errors.heading" />
        </div>

        <div class="grid gap-2">
            <Label :for="`${id}-size`">{{ $t('Logo size') }}</Label>
            <select
                :id="`${id}-size`"
                class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                :value="props.modelValue.logoSize"
                @change="
                    set(
                        'logoSize',
                        ($event.target as HTMLSelectElement)
                            .value as Data['logoSize'],
                    )
                "
            >
                <option value="small">{{ $t('Small') }}</option>
                <option value="large">{{ $t('Large') }}</option>
            </select>
            <InputError :message="props.errors.logoSize" />
        </div>

        <div class="grid gap-2">
            <span class="text-sm font-medium text-text">
                {{ $t('Picked sponsors') }}
            </span>
            <p v-if="loading" class="text-sm text-text-muted">
                {{ $t('Loading…') }}
            </p>
            <p v-else-if="failed" class="text-sm text-danger">
                {{ $t('The sponsors could not be loaded.') }}
            </p>
            <p v-else-if="choices.length === 0" class="text-sm text-text-muted">
                {{ $t('This brand has no sponsors yet.') }}
            </p>

            <ol v-if="picked.length > 0" class="flex flex-col gap-2">
                <SponsorOptionRow
                    v-for="(option, index) in picked"
                    :key="option.id"
                    :option="option"
                    :badge="option.active ? null : $t('Inactive')"
                >
                    <template #actions>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            :disabled="index === 0"
                            :aria-label="
                                $t('Move :name up', { name: option.name })
                            "
                            @click="
                                set(
                                    'sponsorIds',
                                    moveUp(props.modelValue.sponsorIds, index),
                                )
                            "
                        >
                            <ArrowUp class="size-4" />
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            :disabled="index === picked.length - 1"
                            :aria-label="
                                $t('Move :name down', { name: option.name })
                            "
                            @click="
                                set(
                                    'sponsorIds',
                                    moveDown(
                                        props.modelValue.sponsorIds,
                                        index,
                                    ),
                                )
                            "
                        >
                            <ArrowDown class="size-4" />
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            :aria-label="
                                $t('Remove :name', { name: option.name })
                            "
                            @click="
                                set(
                                    'sponsorIds',
                                    withoutId(
                                        props.modelValue.sponsorIds,
                                        option.id,
                                    ),
                                )
                            "
                        >
                            <X class="size-4" />
                        </Button>
                    </template>
                </SponsorOptionRow>
            </ol>

            <p v-if="noneActive" role="status" class="text-sm text-warning">
                {{
                    $t(
                        'None of the picked sponsors is active, so the block shows nothing.',
                    )
                }}
            </p>

            <div v-if="addable.length > 0" class="flex items-center gap-2">
                <select
                    v-model="addChoice"
                    :aria-label="$t('Choose a sponsor')"
                    class="flex-1 rounded-md border border-border bg-surface px-3 py-2 text-sm"
                >
                    <option value="">{{ $t('Choose a sponsor') }}</option>
                    <option
                        v-for="choice in addable"
                        :key="choice.id"
                        :value="choice.id"
                    >
                        {{ choice.name }}
                        {{ choice.active ? '' : `(${$t('Inactive')})` }}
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
