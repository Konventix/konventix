<script setup lang="ts">
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

/**
 * The log's filter row (entrance PWA design §4.5): result, checkpoint and a
 * time range, the range in the event's own clock. Stateless: it shows what the
 * page holds and reports a change; the page turns that into a visit.
 */
defineProps<{
    filters: {
        result: string | null;
        checkpoint: string | null;
        from: string | null;
        to: string | null;
    };
    checkpoints: { id: string; name: string }[];
    timezone: string;
}>();

const emit = defineEmits<{
    (e: 'update:filter', name: string, value: string | null): void;
}>();

/** Sentinel for the "All …" option; never leaves this component. */
const ALL = '__all__';

const pick = (name: string, value: unknown): void =>
    emit('update:filter', name, value === ALL ? null : String(value));

const typed = (name: string, value: string | number | null): void =>
    emit(
        'update:filter',
        name,
        value === null || value === '' ? null : String(value),
    );
</script>

<template>
    <div class="flex flex-wrap items-end gap-2">
        <div class="flex flex-col gap-1">
            <label for="log-result" class="text-xs text-text-muted">
                {{ $t('Result') }}
            </label>
            <Select
                :model-value="filters.result ?? ALL"
                @update:model-value="(value) => pick('result', value)"
            >
                <SelectTrigger id="log-result" class="w-48">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem :value="ALL">
                        {{ $t('All results') }}
                    </SelectItem>
                    <SelectItem value="rejected">
                        {{ $t('Rejected only') }}
                    </SelectItem>
                    <SelectItem value="cancelled">
                        {{ $t('Cancelled only') }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>

        <div class="flex flex-col gap-1">
            <label for="log-checkpoint" class="text-xs text-text-muted">
                {{ $t('Checkpoint') }}
            </label>
            <Select
                :model-value="filters.checkpoint ?? ALL"
                @update:model-value="(value) => pick('checkpoint', value)"
            >
                <SelectTrigger id="log-checkpoint" class="w-52">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem :value="ALL">
                        {{ $t('All checkpoints') }}
                    </SelectItem>
                    <SelectItem
                        v-for="checkpoint in checkpoints"
                        :key="checkpoint.id"
                        :value="checkpoint.id"
                    >
                        {{ checkpoint.name }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>

        <div class="flex flex-col gap-1">
            <label for="log-from" class="text-xs text-text-muted">
                {{ $t('From') }}
            </label>
            <Input
                id="log-from"
                type="datetime-local"
                class="w-52"
                :model-value="filters.from ?? ''"
                @change="
                    (event: Event) =>
                        typed('from', (event.target as HTMLInputElement).value)
                "
            />
        </div>

        <div class="flex flex-col gap-1">
            <label for="log-to" class="text-xs text-text-muted">
                {{ $t('To') }}
            </label>
            <Input
                id="log-to"
                type="datetime-local"
                class="w-52"
                :model-value="filters.to ?? ''"
                @change="
                    (event: Event) =>
                        typed('to', (event.target as HTMLInputElement).value)
                "
            />
        </div>

        <p class="pb-2 text-xs text-text-muted">
            {{ $t('Times are in :zone', { zone: timezone }) }}
        </p>
    </div>
</template>
