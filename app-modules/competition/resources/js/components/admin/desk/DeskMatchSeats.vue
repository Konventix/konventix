<script setup lang="ts">
import { computed } from 'vue';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';

/**
 * #819: the desk's "Show seats" for one match — Resources' seat locator in the
 * `competition.desk.check-in` slot, handed both rosters of the match the way
 * the check-in desk hands one team's. Renders nothing while no match is chosen
 * or no panel exists (an account without `view-resources`).
 */
type Match = Konventix.Competition.Data.DeskMatchData;

const props = defineProps<{
    slots: Konventix.Competition.Data.CompetitionSlotData[];
    match: Match | null;
}>();

const members = computed(() =>
    (props.match?.sides ?? []).flatMap((side) => side.members),
);
const title = computed(() =>
    (props.match?.sides ?? []).map((side) => side.teamName ?? '—').join(' vs '),
);
const names = computed(() =>
    Object.fromEntries(
        members.value.map((member) => [member.userId, member.displayName]),
    ),
);
</script>

<template>
    <template
        v-for="slot in props.slots"
        :key="`${slot.module}-${slot.component}`"
    >
        <component
            :is="resolveRegisteredComponent(slot.component)"
            v-if="
                props.match !== null &&
                resolveRegisteredComponent(slot.component)
            "
            v-bind="slot.props"
            :subject-ids="members.map((member) => member.userId)"
            :subject-names="names"
            :heading="$t('Seats of :team', { team: title })"
        />
    </template>
</template>
