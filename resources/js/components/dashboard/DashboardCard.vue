<script setup lang="ts" generic="T">
import { computed, onMounted, ref, watch } from 'vue';
import type { Ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { usePollWhileVisible } from '@/composables/usePollWhileVisible';
import { useSelectedEventRunning } from './useSelectedEventRunning';

/**
 * The frame of every console dashboard card (#503). A module's card
 * component (`<module>/dashboard/<Name>Card`) renders this with its title
 * and draws its figures in the default slot, which receives the endpoint's
 * JSON as `data`.
 *
 * - `endpoint`: the card's own data route (relative URL from the page);
 * - `period`: the page's period as a query string (`period=30d`), appended
 *   so the card reads exactly the period the page shows;
 * - `live`: a readiness card — refreshed every 60 s while an event of the
 *   selected brand runs, paused in a background tab;
 * - `isEmpty`/`emptyText`: the card's own "nothing here" rule and wording.
 *
 * The first load shows a skeleton; a failed first load an error line
 * with a retry; a refresh keeps the last content until the new one arrives,
 * and a failed refresh keeps it too, with a small error line below. A
 * response overtaken by a newer request is dropped. The skeleton is
 * `aria-busy`; a failed first load is announced as an alert, a failed refresh
 * as a status.
 */
const props = withDefaults(
    defineProps<{
        title: string;
        endpoint: string;
        period: string;
        live?: boolean;
        isEmpty?: (data: T) => boolean;
        emptyText?: string;
    }>(),
    { live: false, isEmpty: undefined, emptyText: undefined },
);

defineSlots<{ default(props: { data: T }): unknown }>();

const data = ref(null) as Ref<T | null>;
const state = ref<'loading' | 'error' | 'ready'>('loading');
const refreshFailed = ref(false);
let latest = 0;

const url = computed(() =>
    props.period === '' ? props.endpoint : `${props.endpoint}?${props.period}`,
);

async function load(): Promise<void> {
    const ticket = ++latest;

    if (data.value === null) {
        state.value = 'loading';
    }

    try {
        const response = await fetch(url.value, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        const body = (await response.json()) as T;

        if (ticket === latest) {
            data.value = body;
            state.value = 'ready';
            refreshFailed.value = false;
        }
    } catch {
        if (ticket === latest) {
            // Only the first load shows the error state; a failed refresh
            // keeps the last good content and adds a small error line.
            if (data.value === null) {
                state.value = 'error';
            } else {
                refreshFailed.value = true;
            }
        }
    }
}

onMounted(() => void load());

watch(url, () => {
    data.value = null;
    refreshFailed.value = false;
    void load();
});

const running = useSelectedEventRunning();
const polling = computed(() => props.live && running.value);

usePollWhileVisible(60_000, () => void load(), polling);

const empty = computed(
    () =>
        data.value !== null &&
        props.isEmpty !== undefined &&
        props.isEmpty(data.value),
);
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ title }}</CardTitle>
        </CardHeader>
        <CardContent>
            <div
                v-if="state === 'loading'"
                class="flex flex-col gap-2"
                aria-busy="true"
                data-test="card-loading"
            >
                <Skeleton class="h-8 w-24" />
                <Skeleton class="h-32 w-full" />
            </div>
            <div
                v-else-if="state === 'error'"
                class="flex flex-col items-start gap-2"
                data-test="card-error"
            >
                <p class="text-sm text-danger" role="alert">
                    {{ $t('Could not load this card.') }}
                </p>
                <Button size="sm" variant="outline" @click="load">
                    {{ $t('Retry') }}
                </Button>
            </div>
            <p
                v-else-if="empty"
                class="text-sm text-text-muted"
                data-test="card-empty"
            >
                {{ emptyText ?? $t('Nothing in this period.') }}
            </p>
            <template v-else-if="data !== null">
                <slot :data="data" />
                <p
                    v-if="refreshFailed"
                    class="mt-2 text-xs text-danger"
                    data-test="card-refresh-error"
                    role="status"
                >
                    {{ $t('Could not refresh this card.') }}
                </p>
            </template>
        </CardContent>
    </Card>
</template>
