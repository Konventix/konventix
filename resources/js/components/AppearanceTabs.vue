<script setup lang="ts">
import { Monitor, Moon, Sun } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { useAppearance } from '@/composables/useAppearance';
import { useCookieSettingsDialog } from '@/composables/useCookieSettingsDialog';

const { appearance, updateAppearance } = useAppearance();
const { open } = useCookieSettingsDialog();

const tabs = computed(
    () =>
        [
            { value: 'light', Icon: Sun, label: trans('Light') },
            { value: 'dark', Icon: Moon, label: trans('Dark') },
            { value: 'system', Icon: Monitor, label: trans('System') },
        ] as const,
);
</script>

<template>
    <div>
        <div class="inline-flex gap-1 rounded-controls-lg bg-surface-muted p-1">
            <button
                v-for="{ value, Icon, label } in tabs"
                :key="value"
                @click="updateAppearance(value)"
                :class="[
                    'flex items-center rounded-controls px-3.5 py-1.5 transition-colors',
                    appearance === value
                        ? 'bg-surface text-text shadow-controls'
                        : 'text-text-muted hover:bg-surface/60 hover:text-text',
                ]"
            >
                <component :is="Icon" class="-ml-1 h-4 w-4" />
                <span class="ml-1.5 text-sm">{{ label }}</span>
            </button>
        </div>

        <p class="mt-2 text-xs text-text-muted">
            {{
                $t(
                    'Your choice is kept in a cookie for a year so it survives closing the browser — you can turn that off under',
                )
            }}
            <button
                type="button"
                class="underline underline-offset-4 hover:text-text"
                @click="open()"
            >
                {{ $t('Cookie settings') }}
            </button>
            .
        </p>
    </div>
</template>
