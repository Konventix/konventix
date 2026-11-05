<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import { useConfirm } from '@/composables/useConfirm';
import { cancel, publish } from '@/routes/admin/events/staffing/shifts';
import { coverageTone, formatRange } from '../../lib/roster';
import { rosterAction } from '../../lib/rosterActions';
import ShiftPanel from './ShiftPanel.vue';

type Shift = Konventix.Staffing.Data.RosterShiftData;

/**
 * One shift of the list view (design §4.1): time on the event's clock,
 * title, team, state and "filled / required", the left edge tinted by
 * coverage with the coverage in words beside it. The whole summary is one
 * button that expands the shift panel.
 *
 * Narrow screens (#674) stack it: title and team on top, then time, state
 * and count, the chevron fixed at the right edge. From `lg` up it is the
 * one-line row; `contents` hands the time, state and count to the button's
 * own flex line and `order` puts them back in their desktop sequence. The
 * title may wrap and break inside a long word, so it never runs under its
 * neighbours.
 */
const props = defineProps<{
    shift: Shift;
    roster: Konventix.Staffing.Data.RosterData;
}>();

const emit = defineEmits<{ edit: [Shift] }>();

const expanded = ref(false);
const ask = useConfirm();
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

async function onCancel(): Promise<void> {
    const description =
        people.value.length > 0
            ? trans(
                  'Everyone on it is released. Their crew badge for this event is revoked where this was their only shift.',
              )
            : trans('Nobody is on this shift yet.');

    if (
        !(await ask({
            title: trans('Cancel :title?', { title: props.shift.title }),
            body: [description, ...people.value].join(' · '),
            confirmLabel: trans('Cancel shift'),
            cancelLabel: trans('Keep'),
            destructive: true,
        }))
    ) {
        return;
    }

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
            class="grid min-h-11 w-full grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 border-l-4 px-4 py-3 text-left hover:bg-subtle focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none lg:flex lg:flex-wrap lg:gap-x-4"
            :class="coverageTone(shift.coverage)"
            :aria-expanded="expanded"
            :aria-controls="expanded ? panelId : undefined"
            @click="expanded = !expanded"
        >
            <span
                class="col-start-1 row-start-1 min-w-0 [overflow-wrap:anywhere] lg:order-2 lg:flex-[1_1_12rem]"
            >
                <span class="block font-medium">{{ shift.title }}</span>
                <span class="block text-sm text-text-muted">{{
                    teamName
                }}</span>
            </span>
            <span
                class="col-start-1 row-start-2 flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 lg:contents"
            >
                <span
                    class="font-mono text-sm tabular-nums lg:order-1 lg:min-w-28 lg:shrink-0"
                >
                    {{
                        formatRange(
                            shift.startsAt,
                            shift.endsAt,
                            roster.event.timezone,
                        )
                    }}
                </span>
                <Badge
                    v-if="shift.state !== 'published'"
                    as="span"
                    variant="outline"
                    class="lg:order-3"
                >
                    {{ stateLabel }}
                </Badge>
                <span v-if="coverageLabel" class="text-sm lg:order-3">{{
                    coverageLabel
                }}</span>
                <span class="text-sm tabular-nums lg:order-3">
                    {{ shift.filled }} / {{ shift.required }}
                    <span class="sr-only">{{ $t('slots filled') }}</span>
                </span>
            </span>
            <ChevronDown
                class="col-start-2 row-span-2 row-start-1 size-4 shrink-0 transition-transform lg:order-4"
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
                @cancel="onCancel"
            />
        </div>
    </article>
</template>
