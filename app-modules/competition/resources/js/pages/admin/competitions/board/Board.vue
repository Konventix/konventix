<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { board as boardRoute } from '@/routes/admin/competitions';

/**
 * The competition board (board design §7). Task 22 replaces the list below
 * with the timeline; the event picker and the prop shape are final.
 */
const props = defineProps<{
    page: Konventix.Competition.Data.BoardPageData;
}>();

function choose(eventId: string): void {
    router.get(boardRoute().url, { event: eventId }, { preserveState: false });
}
</script>

<template>
    <Head :title="$t('Competition board')" />

    <div class="flex w-full flex-col gap-4 p-4">
        <Heading as="h1" :title="$t('Competition board')" />

        <label class="flex items-center gap-2 text-sm">
            <span>{{ $t('Event') }}</span>
            <select
                class="rounded-md border border-border bg-surface px-2 py-1"
                :value="props.page.selectedEventId ?? ''"
                @change="choose(($event.target as HTMLSelectElement).value)"
            >
                <option value="" disabled>{{ $t('Choose an event') }}</option>
                <option
                    v-for="event in props.page.events"
                    :key="event.id"
                    :value="event.id"
                >
                    {{ event.name }}
                </option>
            </select>
        </label>

        <ul v-if="props.page.board" class="flex flex-col gap-1 text-sm">
            <li v-for="row in props.page.board.rows" :key="row.competitionId">
                {{ row.name }}
            </li>
        </ul>
    </div>
</template>
