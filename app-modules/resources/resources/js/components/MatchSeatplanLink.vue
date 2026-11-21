<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Armchair } from '@lucide/vue';
import { Button } from '@/components/ui/button';

/**
 * Resources' contribution to Competition's `competition.match.seats` slot
 * (#815): on a match page, for a member of either side, the way to the event's
 * seat plan with the match's players ringed. Competition decides who sees the
 * slot; `url` is null when the event has no published plan, and then nothing
 * renders. `count` is how many players the link asks for — the plan rings only
 * those it already names (ADR-0089).
 */
const props = defineProps<{
    url: string | null;
    count: number;
}>();
</script>

<template>
    <Button v-if="props.url !== null" as-child variant="outline" class="w-fit">
        <Link :href="props.url" data-test="match-seatplan-link">
            <Armchair class="size-4" aria-hidden="true" />
            {{ $t('Where the players sit (seating plan)') }}
        </Link>
    </Button>
</template>
