<script setup lang="ts">
/**
 * The running version in a footer column (D-PLT-18). Both props are resolved
 * server-side by `Konventix\Platform\Blocks\Types\InstanceVersionBlock`: the
 * prefix already in the reader's language, and the version already reduced to
 * Major.Minor (or `dev`) — this component prints what it is handed and knows
 * nothing about the exact build.
 */
defineProps<{
    prefix: string;
    version: string;
}>();
</script>

<template>
    <p class="text-sm text-text-muted" data-test="instance-version">
        {{ prefix }} {{ version }}
    </p>
</template>
