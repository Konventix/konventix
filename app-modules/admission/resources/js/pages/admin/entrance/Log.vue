<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import EntranceTabs from '../../../components/entrance/EntranceTabs.vue';

/**
 * Placeholder: Task 5.9 replaces this with the real log table and filters
 * (and its copy). It exists so the route renders and the controller tests can
 * assert the component and its props.
 */
defineProps<{
    tabs: Konventix.Admission.Data.EntranceTabsData;
    rows: { data: Konventix.Admission.Data.CheckInLogRowData[] };
    checkpoints: Konventix.Admission.Data.CheckInLogCheckpointData[];
    timezone: string;
}>();
</script>

<template>
    <Head :title="tabs.eventName" />

    <EntranceTabs :tabs="tabs" />
</template>
