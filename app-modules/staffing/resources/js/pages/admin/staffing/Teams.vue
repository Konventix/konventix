<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';

/**
 * The teams of one event (design §4.2). A stub that shows the props until
 * the page lands (#130, Task 8).
 */
const props = defineProps<{
    event: Konventix.Staffing.Data.RosterEventData;
    teams: Konventix.Staffing.Data.RosterTeamData[];
    canManageTeams: boolean;
}>();
</script>

<template>
    <Head :title="$t('Teams')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Teams')"
            :description="props.event.name ?? $t('Untitled event')"
        />

        <pre class="overflow-x-auto text-xs" data-test="staffing-teams">{{
            JSON.stringify(props, null, 2)
        }}</pre>
    </div>
</template>
