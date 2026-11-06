<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/composables/useConfirm';
import { formatDateTime } from '@/lib/datetime';
import {
    cancel as cancelItemRoute,
    destroy as destroyItemRoute,
    publish as publishItemRoute,
} from '@/routes/admin/events/agenda/items';
import { itemStateLabel } from '../../lib/labels';

type ItemRow = Konventix.Agenda.Data.AgendaEditorItemData;
/**
 * The programme's items, one row each, with the lifecycle buttons: publishing
 * one and calling one off are separate acts with separate announcements
 * behind them (design §7). "Edit" is the page's to answer.
 */
const props = defineProps<{
    eventId: string;
    items: Konventix.Agenda.Data.AgendaEditorItemData[];
    tracks: Konventix.Agenda.Data.TrackData[];
    locations: Konventix.Agenda.Data.LocationData[];
}>();

const emit = defineEmits<{
    edit: [item: Konventix.Agenda.Data.AgendaEditorItemData];
}>();

const ask = useConfirm();

function publishItem(item: ItemRow): void {
    if (item.id === null) {
        return;
    }

    router.post(
        publishItemRoute([props.eventId, item.id]).url,
        {},
        { preserveScroll: true },
    );
}

/**
 * D-AGD-08: the item stays on the public page, struck through, carrying
 * this reason — so the reason is asked for rather than assumed. An empty
 * answer still cancels; only dismissing the prompt calls it off.
 */
function cancelItem(item: ItemRow): void {
    if (item.id === null) {
        return;
    }

    const reason = window.prompt(
        trans(
            'Why is this called off? Participants read this on the programme.',
        ),
        item.cancelledReason ?? '',
    );

    if (reason === null) {
        return;
    }

    router.post(
        cancelItemRoute([props.eventId, item.id]).url,
        { reason: reason === '' ? null : reason },
        { preserveScroll: true },
    );
}

async function destroyItem(item: ItemRow): Promise<void> {
    if (
        item.id === null ||
        !(await ask({
            title: trans(
                'Delete this item? Call it off instead if anyone has seen it.',
            ),
            confirmLabel: trans('Delete'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.delete(destroyItemRoute([props.eventId, item.id]).url, {
        preserveScroll: true,
    });
}

const trackNames = computed<Record<string, string>>(() =>
    Object.fromEntries(
        props.tracks
            .filter((track) => track.id !== null)
            .map((track) => [track.id as string, track.name]),
    ),
);

const locationNames = computed<Record<string, string>>(() =>
    Object.fromEntries(
        props.locations
            .filter((location) => location.id !== null)
            .map((location) => [location.id as string, location.name]),
    ),
);

const stateBadgeClass: Record<string, string> = {
    draft: 'bg-surface-muted text-text-muted',
    published: 'bg-success/15 text-success',
    cancelled: 'bg-danger/15 text-danger',
};
</script>

<template>
    <p v-if="items.length === 0" class="text-sm text-text-muted">
        {{ $t('Nothing on the programme yet.') }}
    </p>

    <ul v-else class="flex flex-col gap-3">
        <li
            v-for="item in items"
            :key="item.id ?? item.title"
            class="flex flex-wrap items-start justify-between gap-3 rounded-lg border border-border p-3"
        >
            <div class="flex min-w-0 flex-col gap-1">
                <div class="flex items-center gap-2">
                    <span class="font-medium text-text">
                        {{ item.title }}
                    </span>
                    <span
                        class="rounded px-1.5 py-0.5 text-xs"
                        :class="
                            stateBadgeClass[item.state] ??
                            'bg-surface-muted text-text-muted'
                        "
                    >
                        {{ itemStateLabel(item.state) }}
                    </span>
                </div>
                <p class="text-sm text-text-muted">
                    <span v-if="item.startsAt">{{
                        formatDateTime(item.startsAt)
                    }}</span>
                    <span v-if="item.endsAt">
                        – {{ formatDateTime(item.endsAt) }}</span
                    >
                    <span v-if="item.trackId">
                        · {{ trackNames[item.trackId] }}</span
                    >
                    <span v-if="item.locationId">
                        · {{ locationNames[item.locationId] }}</span
                    >
                    <span v-else-if="item.locationNote">
                        · {{ item.locationNote }}</span
                    >
                </p>
                <p v-if="item.cancelledReason" class="text-sm text-danger">
                    {{ item.cancelledReason }}
                </p>
            </div>

            <div class="flex items-center gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="emit('edit', item)"
                >
                    {{ $t('Edit') }}
                </Button>
                <Button
                    v-if="item.state !== 'published'"
                    type="button"
                    variant="secondary"
                    size="sm"
                    @click="publishItem(item)"
                >
                    {{ $t('Publish') }}
                </Button>
                <Button
                    v-if="item.state !== 'cancelled'"
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="cancelItem(item)"
                >
                    {{ $t('Call off') }}
                </Button>
                <Button
                    v-if="item.state !== 'published'"
                    type="button"
                    variant="ghost"
                    size="sm"
                    :aria-label="$t('Delete item')"
                    @click="destroyItem(item)"
                >
                    <Trash2 class="size-4 text-danger" />
                </Button>
            </div>
        </li>
    </ul>
</template>
