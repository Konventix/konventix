<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

/**
 * The save came back 422 with occupied places the document would delete,
 * recategorise or block (design §6.3). The only resolution in v1 is
 * `release`: the booking is released with reason `plan_conflict` and the
 * registrant's claim goes back to "please choose a seat". Resending
 * carries the same `expectedVersion` — a version that moved meanwhile
 * still answers 409.
 *
 * A `row_booked` conflict (ADR-0090) is different in kind: a row ticket holds
 * the whole row, and releasing one place would thin it, so there is nothing
 * to release. Those are listed with the row's label and the way out — move
 * the row ticket first — and, while any is present, the release button is
 * gone and the only answer is to keep the plan as saved. Nothing the dialog
 * sends ever names a booked row's place.
 */
type Conflict = Konventix.Resources.Data.PlanConflictData;
type Resolution = Konventix.Resources.Data.PlanConflictResolutionData;

const props = defineProps<{
    open: boolean;
    conflicts: Conflict[];
    processing: boolean;
}>();

const emit = defineEmits<{
    'update:open': [open: boolean];
    resolve: [resolutions: Resolution[]];
}>();

// A lookup at call time, never a module constant: the words are catalog
// entries (ADR-0068).
function reasonText(reason: Conflict['reason']): string {
    const reasons: Record<Conflict['reason'], string> = {
        deleted: trans('deleted'),
        category_changed: trans('moved to another category'),
        blocked: trans('blocked'),
        row_booked: trans('in a booked row'),
    };

    return reasons[reason];
}

const releasable = computed(() =>
    props.conflicts.filter((conflict) => conflict.reason !== 'row_booked'),
);
const bookedRows = computed(() =>
    props.conflicts.filter((conflict) => conflict.reason === 'row_booked'),
);

const bookingCount = computed(() =>
    releasable.value.reduce(
        (sum, conflict) => sum + conflict.bookings.length,
        0,
    ),
);

function releaseAll(): void {
    emit(
        'resolve',
        releasable.value.map((conflict): Resolution => ({
            placeId: conflict.placeId,
            resolution: 'release',
        })),
    );
}
</script>

<template>
    <Dialog :open="open" @update:open="(value) => emit('update:open', value)">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Occupied places affected') }}</DialogTitle>
                <DialogDescription v-if="bookedRows.length > 0">
                    {{
                        $t(
                            'A booked row cannot be changed: a row ticket holds every place of it. Move the row ticket to another row first, or undo the change to the row.',
                        )
                    }}
                </DialogDescription>
                <DialogDescription v-else>
                    {{
                        $t(
                            ':places with :bookings would change. Releasing sends the registrants back to choosing a seat; no mail is sent.',
                            {
                                places: $tChoice(
                                    '{1} :count place|[0,*] :count places',
                                    conflicts.length,
                                ),
                                bookings: $tChoice(
                                    '{1} :count active booking|[0,*] :count active bookings',
                                    bookingCount,
                                ),
                            },
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <ul class="flex flex-col gap-2 text-sm">
                <li
                    v-for="conflict in conflicts"
                    :key="conflict.placeId"
                    class="rounded-md border border-border p-2"
                >
                    <div
                        v-if="conflict.reason === 'row_booked'"
                        class="font-medium text-text"
                    >
                        {{ conflict.rowLabel ?? $t('Row') }}
                        <span class="font-normal text-text-muted"
                            >—
                            {{
                                $t(
                                    'booked; place :ref would change (:reason)',
                                    {
                                        ref:
                                            conflict.ref ??
                                            conflict.label ??
                                            conflict.placeId,
                                        reason: reasonText(conflict.reason),
                                    },
                                )
                            }}</span
                        >
                    </div>
                    <div v-else class="font-medium text-text">
                        {{ conflict.ref ?? conflict.label ?? conflict.placeId }}
                        <span class="font-normal text-text-muted"
                            >— {{ reasonText(conflict.reason) }}</span
                        >
                    </div>
                    <ul class="mt-1 text-xs text-text-muted">
                        <li
                            v-for="booking in conflict.bookings"
                            :key="booking.bookingId"
                        >
                            {{
                                booking.holderType === 'operator'
                                    ? $t('Organisation reservation')
                                    : $t('Registration')
                            }}
                            <span
                                v-if="booking.registrationId"
                                class="font-mono"
                                >{{ booking.registrationId }}</span
                            >
                        </li>
                    </ul>
                </li>
            </ul>

            <DialogFooter>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="processing"
                    @click="emit('update:open', false)"
                    >{{ $t('Keep the plan as saved') }}</Button
                >
                <Button
                    v-if="bookedRows.length === 0"
                    type="button"
                    variant="destructive"
                    :disabled="processing"
                    @click="releaseAll"
                >
                    {{
                        $tChoice(
                            '{1} Release :count booking and save|[0,*] Release :count bookings and save',
                            bookingCount,
                        )
                    }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
