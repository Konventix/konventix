<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';

/**
 * The roster board of one event (design §4.1). A stub that shows the props
 * until the board lands (#130, Task 8).
 */
const props = defineProps<{
    roster: Konventix.Staffing.Data.RosterData;
    filters: {
        team: string | null;
        day: string | null;
        gaps: boolean;
        mine: boolean;
    };
}>();
</script>

<template>
    <Head :title="$t('Roster')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.roster.event.name ?? $t('Untitled event')"
            :description="$t('Roster')"
        />

        <pre class="overflow-x-auto text-xs" data-test="staffing-roster">{{
            JSON.stringify(props, null, 2)
        }}</pre>
    </div>
</template>
