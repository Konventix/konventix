<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { usePollWhileVisible } from '@/composables/usePollWhileVisible';
import { formatDateTime } from '@/lib/datetime';
import { useSelectedEventRunning } from './useSelectedEventRunning';

/**
 * "Needs attention" (#503, spec "Zones"): one line per thing somebody
 * should act on now — what, how many, since when the oldest has waited —
 * each a link to where it is done. The list is live: while an event of the
 * selected brand runs it reloads only the `attention` prop every minute
 * (paused in a background tab). Empty means nothing to do.
 */
defineProps<{
    items: Konventix.Platform.Data.AttentionItemData[];
}>();

const running = useSelectedEventRunning();

usePollWhileVisible(
    60_000,
    () => router.reload({ only: ['attention'] }),
    running,
);
</script>

<template>
    <p v-if="!items.length" class="text-sm text-text-muted" role="status">
        {{ $t('All done') }}
    </p>
    <ul
        v-else
        class="flex flex-col divide-y divide-border rounded-surfaces edge-surfaces border-border"
    >
        <li v-for="item in items" :key="item.key">
            <Link
                :href="item.url"
                class="flex items-center justify-between gap-4 p-3 hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-offset-2"
            >
                <span class="flex min-w-0 flex-col">
                    <span class="font-medium text-text">{{ item.label }}</span>
                    <span v-if="item.oldestAt" class="text-xs text-text-muted">
                        {{
                            $t('Oldest since :time', {
                                time: formatDateTime(item.oldestAt),
                            })
                        }}
                    </span>
                </span>
                <span
                    class="text-xl font-semibold tabular-nums"
                    :class="
                        item.severity === 'warning'
                            ? 'text-warning'
                            : 'text-text'
                    "
                    data-test="attention-count"
                    >{{ item.count }}</span
                >
            </Link>
        </li>
    </ul>
</template>
