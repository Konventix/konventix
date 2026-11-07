<script setup lang="ts">
import { rowTicketFigures } from './rowTickets';

/**
 * "Your row" on the change-row page: the row the ticket sits in today, with
 * the group's name and the row's figures. Display only; `where` is the plan
 * and zone line the page already builds for the rows on offer.
 */
defineProps<{
    currentRow: Konventix.Resources.Data.RowTargetData | null;
    groupName: string | null;
    people: number;
    where: string;
}>();
</script>

<template>
    <section
        class="flex flex-col gap-1 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
        aria-labelledby="current-row-heading"
    >
        <h2 id="current-row-heading" class="text-sm font-medium">
            {{ $t('Your row') }}
        </h2>
        <p class="text-base text-text">
            {{ currentRow?.label ?? $t('No row yet') }}
            <span v-if="groupName" class="text-text-muted">
                · {{ groupName }}</span
            >
        </p>
        <p v-if="currentRow" class="text-sm text-text-muted">
            {{ rowTicketFigures(people, currentRow.seatCount)
            }}<template v-if="where"> · {{ where }}</template>
        </p>
    </section>
</template>
