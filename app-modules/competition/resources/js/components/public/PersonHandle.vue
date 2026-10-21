<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

/**
 * A person on a tournament page (ADR-0065): the handle, as a link to the
 * profile where the server sent one (Community is active and the viewer may
 * open it), and a neutral "Player" for somebody with no handle — erased, or
 * a profile that never arrived. The page is never handed a real name, so
 * there is none to fall back to.
 */
const props = defineProps<{
    person: Konventix.Competition.Data.RosterMemberData;
}>();
</script>

<template>
    <span>
        <Link
            v-if="props.person.username && props.person.profileUrl"
            :href="props.person.profileUrl"
            class="underline underline-offset-4 hover:text-accent"
            >@{{ props.person.username }}</Link
        >
        <template v-else-if="props.person.username"
            >@{{ props.person.username }}</template
        >
        <template v-else>{{ $t('Player') }}</template>
    </span>
</template>
