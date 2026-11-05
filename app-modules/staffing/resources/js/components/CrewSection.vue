<script setup lang="ts">
import { useId } from 'vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { getInitials } from '@/composables/useInitials';

/**
 * Staffing's contribution to Event's `event.landing` slot (#130): the
 * event's crew by team, and the crew in no team as a group of their own
 * (`name` null, #661). `crew` is null when the brand has Staffing off or
 * nobody on the crew allows being listed, and then nothing renders — see
 * `StaffingServiceProvider::registerSlots()`.
 *
 * A person is their handle and chosen name, never an address (ADR-0065).
 * A team card shows at most a dozen people; `memberCount` counts them all.
 */
const props = defineProps<{
    crew: Konventix.Staffing.Data.CrewSectionData | null;
}>();

const headingId = useId();
</script>

<template>
    <section
        v-if="props.crew"
        class="flex flex-col gap-3"
        :aria-labelledby="headingId"
    >
        <h2 :id="headingId" class="text-lg font-medium">
            {{ $t('Crew') }}
        </h2>

        <ul class="grid gap-3 sm:grid-cols-2">
            <li
                v-for="team in props.crew.teams"
                :key="team.name ?? ''"
                class="flex flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
            >
                <div class="flex items-center justify-between gap-2">
                    <span class="font-medium text-text">{{
                        team.name ?? $t('Further crew')
                    }}</span>
                    <Badge v-if="team.area" as="span" variant="outline">
                        {{ team.area }}
                    </Badge>
                </div>

                <ul class="flex flex-wrap gap-3">
                    <li
                        v-for="member in team.members"
                        :key="member.handle"
                        class="flex items-center gap-2"
                    >
                        <span class="relative">
                            <Avatar class="size-8 overflow-hidden rounded-full">
                                <AvatarImage
                                    v-if="member.avatarUrl"
                                    :src="member.avatarUrl"
                                    alt=""
                                />
                                <AvatarFallback class="text-xs text-text">
                                    {{ getInitials(member.displayName) }}
                                </AvatarFallback>
                            </Avatar>
                            <!-- The presence dot's ring is part of the dot (plan "Resolved" 25). -->
                            <!-- eslint-disable konventix/no-raw-shape-utilities -->
                            <span
                                v-if="member.onDutyNow"
                                class="absolute -right-0.5 -bottom-0.5 size-3 rounded-full border-2 border-surface-raised bg-success"
                                :title="$t('On duty now')"
                                aria-hidden="true"
                            />
                            <!-- eslint-enable konventix/no-raw-shape-utilities -->
                        </span>
                        <span class="text-sm text-text">
                            @{{ member.handle }}
                            <span v-if="member.onDutyNow" class="sr-only">
                                ({{ $t('On duty now') }})
                            </span>
                        </span>
                    </li>
                </ul>

                <p
                    v-if="team.memberCount > team.members.length"
                    class="text-sm text-text-muted"
                >
                    {{
                        $t('+:count more', {
                            count: String(
                                team.memberCount - team.members.length,
                            ),
                        })
                    }}
                </p>
            </li>
        </ul>
    </section>
</template>
