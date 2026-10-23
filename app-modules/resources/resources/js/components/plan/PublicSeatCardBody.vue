<script setup lang="ts">
import type { SeatCard } from './publicSeatplan';

/**
 * What the public seat plan's card says under its heading (D-RES-16, ADR-0093),
 * the same in the popover and in the bottom sheet: the place's state in words,
 * who has it — a handle, only where the plan was given one (ADR-0089), as a link
 * where the viewer may open the profile (D-RES-18) — and, for a place of a
 * booked row, the row ticket with the row's label and, under the event's
 * switch, the buyer's group name. Everything is text: colour never carries a
 * state alone (ADR-0055).
 */
defineProps<{
    card: SeatCard;
    /** Where the handle links to for this viewer, or null for plain text. */
    profileUrl: string | null;
}>();
</script>

<template>
    <div class="flex flex-col gap-3 text-sm" data-seat-card-body>
        <p
            class="font-medium"
            :class="card.state === 'mine' ? 'text-success' : 'text-text'"
            :data-state="card.state"
            data-seat-card-state
        >
            {{ card.stateText }}
        </p>

        <dl
            v-if="
                card.handle ||
                card.rowTicket?.rowLabel ||
                card.rowTicket?.groupName
            "
            class="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1"
        >
            <template v-if="card.handle">
                <dt class="text-text-muted">{{ $t('Taken by') }}</dt>
                <dd class="min-w-0 break-words" data-seat-card-handle>
                    <a
                        v-if="profileUrl"
                        :href="profileUrl"
                        class="underline underline-offset-4"
                        :aria-label="
                            $t('Profile of :handle', {
                                handle: `@${card.handle}`,
                            })
                        "
                        data-seat-card-profile
                        >@{{ card.handle }}</a
                    >
                    <template v-else>@{{ card.handle }}</template>
                </dd>
            </template>
            <template v-if="card.rowTicket?.rowLabel">
                <dt class="text-text-muted">{{ $t('Row ticket') }}</dt>
                <dd class="min-w-0 break-words" data-seat-card-row>
                    {{ card.rowTicket.rowLabel }}
                </dd>
            </template>
            <template v-if="card.rowTicket?.groupName">
                <dt class="text-text-muted">{{ $t('Group name') }}</dt>
                <dd class="min-w-0 break-words" data-seat-card-group>
                    {{ card.rowTicket.groupName }}
                </dd>
            </template>
        </dl>
    </div>
</template>
