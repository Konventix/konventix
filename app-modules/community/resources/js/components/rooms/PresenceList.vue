<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Badge } from '@/components/ui/badge';
import { handleLabel } from './handle';

/**
 * "Who's here" (design §5, spec A5): the room's people, with the door's
 * badge beside the dot, and — in the event room — a second group for the
 * people on the live hub page. Display only: a row carries no account id
 * (ADR-0064), so it is keyed by the opaque `ref`, and no real name
 * (ADR-0065): a person is `@handle`.
 */
defineProps<{
    presence: Konventix.Community.Data.ShoutboxPresenceData[];
    hubVisitors: Konventix.Community.Data.ShoutboxPresenceData[];
}>();

function statusLabel(
    status: Konventix.Community.Enums.ConnectionStatus,
): string {
    switch (status) {
        case 'online':
            return trans('Online');
        case 'away':
            return trans('Away');
        case 'offline':
            return trans('Offline');
    }
}
</script>

<template>
    <div class="flex flex-col gap-3">
        <h2 id="presence-heading" class="text-base font-medium text-text">
            {{ $t("Who's here") }}
        </h2>
        <p
            v-if="presence.length === 0 && hubVisitors.length === 0"
            class="text-sm text-text-muted"
        >
            {{ $t('Nobody right now.') }}
        </p>

        <ul
            v-if="presence.length > 0"
            class="flex flex-col gap-2"
            aria-labelledby="presence-heading"
        >
            <li
                v-for="person in presence"
                :key="person.ref"
                class="flex items-center gap-2 text-sm text-text"
            >
                <span
                    class="inline-block size-2 shrink-0 rounded-full"
                    :class="
                        person.status === 'online' ? 'bg-success' : 'bg-warning'
                    "
                    aria-hidden="true"
                />
                <span class="truncate">
                    {{ handleLabel(person.username) }}
                </span>
                <span class="sr-only">({{ statusLabel(person.status) }})</span>
                <Badge
                    v-if="person.checkedIn"
                    variant="secondary"
                    class="ml-auto"
                >
                    {{ $t('Checked in') }}
                </Badge>
            </li>
        </ul>

        <template v-if="hubVisitors.length > 0">
            <h3
                id="presence-hub-heading"
                class="text-sm font-medium text-text-muted"
            >
                {{ $t('On the hub') }}
            </h3>
            <ul
                class="flex flex-col gap-2"
                aria-labelledby="presence-hub-heading"
            >
                <li
                    v-for="person in hubVisitors"
                    :key="person.ref"
                    class="flex items-center gap-2 text-sm text-text-muted"
                >
                    <span class="truncate">
                        {{ handleLabel(person.username) }}
                    </span>
                    <span class="sr-only"
                        >({{ statusLabel(person.status) }})</span
                    >
                </li>
            </ul>
        </template>
    </div>
</template>
