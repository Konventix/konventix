<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import { cancel, publish } from '@/routes/admin/events/staffing/shifts';
import { coverageTone, formatRange } from '../../lib/roster';
import { rosterAction } from '../../lib/rosterActions';
import ConfirmDialog from './ConfirmDialog.vue';
import ShiftPanel from './ShiftPanel.vue';

type Shift = Konventix.Staffing.Data.RosterShiftData;

/**
 * One shift of the list view (design §4.1): time on the event's clock,
 * title, team, state and "filled / required", the left edge tinted by
 * coverage with the coverage in words beside it. The whole summary is one
 * button that expands the shift panel.
 */
const props = defineProps<{
    shift: Shift;
    roster: Konventix.Staffing.Data.RosterData;
}>();

const emit = defineEmits<{ edit: [Shift] }>();

const expanded = ref(false);
const confirmingCancel = ref(false);
const panelId = computed(() => `shift-panel-${props.shift.id}`);

const teamName = computed(
    () =>
        props.roster.teams.find((team) => team.id === props.shift.teamId)
            ?.name ?? '',
);

const stateLabel = computed(
    () =>
        ({
            draft: trans('Draft'),
            published: trans('Published'),
            cancelled: trans('Cancelled'),
        })[props.shift.state],
);

/** Coverage in words, for a published shift; a draft or cancelled one says so in its state. */
const coverageLabel = computed(() => {
    switch (props.shift.coverage) {
        case 'full':
            return trans('Fully staffed');
        case 'pending':
            return trans('Requests pending');
        case 'gap':
            return trans('Gap');
        default:
            return null;
    }
});

/** Everyone the cancellation releases, named in its confirmation. */
const people = computed(() =>
    props.shift.roles.flatMap((role) =>
        role.assignments.map((assignment) =>
            assignment.username
                ? `${assignment.displayName ?? trans('Unnamed member')} @${assignment.username}`
                : (assignment.displayName ?? trans('Unnamed member')),
        ),
    ),
);

function onPublish(): void {
    rosterAction(
        props.shift.id,
        publish({ event: props.roster.event.id, shift: props.shift.id }).url,
    );
}

function onCancel(): void {
    rosterAction(
        props.shift.id,
        cancel({ event: props.roster.event.id, shift: props.shift.id }).url,
    );
}
</script>

<template>
    <article
        class="overflow-hidden rounded-lg border border-border bg-surface"
        :data-test="`shift-${shift.id}`"
    >
        <button
            type="button"
            class="flex w-full flex-wrap items-center gap-x-4 gap-y-1 border-l-4 px-4 py-3 text-left hover:bg-subtle focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            :class="coverageTone(shift.coverage)"
            :aria-expanded="expanded"
            :aria-controls="panelId"
            @click="expanded = !expanded"
        >
            <span class="w-28 shrink-0 font-mono text-sm tabular-nums">
                {{
                    formatRange(
                        shift.startsAt,
                        shift.endsAt,
                        roster.event.timezone,
                    )
                }}
            </span>
            <span class="min-w-0 flex-1">
                <span class="block font-medium">{{ shift.title }}</span>
                <span class="block text-sm text-text-muted">{{
                    teamName
                }}</span>
            </span>
            <Badge
                v-if="shift.state !== 'published'"
                as="span"
                variant="outline"
            >
                {{ stateLabel }}
            </Badge>
            <span v-if="coverageLabel" class="text-sm">{{
                coverageLabel
            }}</span>
            <span class="text-sm tabular-nums">
                {{ shift.filled }} / {{ shift.required }}
                <span class="sr-only">{{ $t('slots filled') }}</span>
            </span>
            <ChevronDown
                class="size-4 shrink-0 transition-transform"
                :class="{ 'rotate-180': expanded }"
                aria-hidden="true"
            />
        </button>

        <div v-if="expanded" :id="panelId">
            <ShiftPanel
                :shift="shift"
                :roster="roster"
                @edit="emit('edit', shift)"
                @publish="onPublish"
                @cancel="confirmingCancel = true"
            />
        </div>

        <ConfirmDialog
            v-model:open="confirmingCancel"
            :title="$t('Cancel :title?', { title: shift.title })"
            :description="
                people.length > 0
                    ? $t(
                          'Everyone on it is released. Their crew badge for this event is revoked where this was their only shift.',
                      )
                    : $t('Nobody is on this shift yet.')
            "
            :confirm-label="$t('Cancel shift')"
            :names="people"
            @confirm="onCancel"
        />
    </article>
</template>
