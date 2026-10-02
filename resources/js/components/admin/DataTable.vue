<script setup lang="ts" generic="TData">
/** @deprecated Import `DataTable` from `@/components/admin/data-table` (#403); removed in Task 29. */
import DataTable from './data-table/DataTable.vue';

defineOptions({ inheritAttrs: false });
</script>

<template>
    <DataTable v-bind="$attrs as any" />
</template>
