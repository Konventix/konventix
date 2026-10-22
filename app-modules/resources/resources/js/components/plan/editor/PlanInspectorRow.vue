<script setup lang="ts">
import { Ungroup } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { rowStateLabel } from '../rowLabels';
import type { DraftSeatRow, SeatRow } from './document';
import { ROW_LABEL_MAX } from './rowEditing';
import { rowMembers } from './rowOrder';
import type { PlanStore } from './usePlanStore';

/**
 * A row selected as a whole (ADR-0090, D-RES-09): its label, the groups-only
 * switch, the places in position order and, from the projection, whether a
 * row claim holds it. The row itself is the document's — label and switch are
 * ordinary mutations the store coalesces while the operator types, and
 * neither is ever a conflict. A booked row cannot get or lose places: the
 * save would be refused with `row_booked`, so the panel says so up front.
 */
const props = defineProps<{
    store: PlanStore;
    row: SeatRow;
    state: Konventix.Resources.Data.SeatRowStateData | null;
}>();

const emit = defineEmits<{ dissolve: [rowId: string] }>();

const store = props.store;

const members = computed(() => rowMembers(store.document.value, props.row.id));
const stateText = computed(() =>
    props.state === null ? null : rowStateLabel(props.state.state),
);
const holder = computed(
    () => props.state?.holderName ?? props.state?.registrationId ?? null,
);

function patch(field: string, apply: (row: DraftSeatRow) => void): void {
    store.applyMutation(`row:${props.row.id}:${field}`, (draft) => {
        const target = draft.seatRows.find(
            (entry) => entry.id === props.row.id,
        );

        if (target) {
            apply(target);
        }
    });
}

function placeName(place: {
    ref: string | null;
    label: string | null;
    id: string;
}): string {
    return place.ref ?? place.label ?? place.id;
}
</script>

<template>
    <section
        class="flex flex-col gap-3"
        :aria-label="$t('Row')"
        data-plan-inspector-row
    >
        <h2 class="text-sm font-semibold text-text">
            <span class="text-text-muted uppercase">{{ $t('Row') }}</span>
            {{ row.label }}
        </h2>

        <div class="grid gap-1">
            <Label for="inspector-row-label">{{ $t('Row label') }}</Label>
            <Input
                id="inspector-row-label"
                :model-value="row.label"
                :maxlength="ROW_LABEL_MAX"
                aria-describedby="inspector-row-label-hint"
                @update:model-value="
                    (value) =>
                        patch('label', (draft) => {
                            draft.label = String(value ?? '');
                        })
                "
            />
            <p id="inspector-row-label-hint" class="text-xs text-text-muted">
                {{
                    $t(
                        'The buyer sees this label, up to :max characters, unique in the plan.',
                        { max: String(ROW_LABEL_MAX) },
                    )
                }}
            </p>
        </div>

        <label class="flex items-center gap-2 text-sm text-text">
            <Checkbox
                :model-value="row.groupsOnly"
                @update:model-value="
                    (value) =>
                        patch('groupsOnly', (draft) => {
                            draft.groupsOnly = value === true;
                        })
                "
            />
            {{ $t('Groups only (keeps single tickets out of this row)') }}
        </label>

        <p v-if="stateText !== null" class="text-sm text-text" data-row-state>
            <span class="font-medium">{{ stateText }}</span>
            <template v-if="holder !== null">
                {{ $t('by') }}
                <a
                    v-if="state?.registrationUrl"
                    :href="state.registrationUrl"
                    class="underline"
                    >{{ holder }}</a
                >
                <template v-else>{{ holder }}</template>
            </template>
            <template v-if="state?.groupName">
                · {{ state.groupName }}</template
            >
        </p>
        <p
            v-if="stateText !== null"
            class="text-xs text-text-muted"
            data-row-booked-hint
        >
            {{
                $t(
                    'A booked row cannot get or lose places: move the row ticket first. Its label and the groups-only switch can change.',
                )
            }}
        </p>

        <div class="grid gap-1">
            <h3 class="text-xs font-semibold text-text-muted uppercase">
                {{
                    $tChoice(
                        '{1} :count place, in position order|[0,*] :count places, in position order',
                        members.length,
                    )
                }}
            </h3>
            <ol class="flex flex-col text-sm">
                <li v-for="(member, index) in members" :key="member.id">
                    <button
                        type="button"
                        class="flex w-full items-center gap-2 rounded-sm px-1 py-0.5 text-left text-text hover:bg-subtle"
                        :aria-label="
                            $t('Select place :ref', { ref: placeName(member) })
                        "
                        @click="store.select([member.id])"
                    >
                        <span class="w-6 shrink-0 text-xs text-text-muted"
                            >{{ index + 1 }}.</span
                        >
                        <span class="truncate">{{ placeName(member) }}</span>
                    </button>
                </li>
            </ol>
        </div>

        <Button
            type="button"
            variant="outline"
            size="sm"
            @click="emit('dissolve', row.id)"
        >
            <Ungroup class="size-4" />
            {{ $t('Dissolve row') }}
        </Button>
    </section>
</template>
