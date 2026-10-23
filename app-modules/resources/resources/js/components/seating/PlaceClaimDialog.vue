<script setup lang="ts">
import { useForm, useHttp } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { focusFirstInvalid } from '@/composables/useFormField';
import {
    options as claimOptions,
    place as placeClaim,
} from '@/routes/admin/seating/claims';
import {
    assignmentsOf,
    buildRows,
    chosenElsewhere,
    hasChanges,
    mayBlank,
    prefillPlace,
    releasesOf,
} from '../../lib/placement';
import type { CurrentPlace, DialogRow, PlaceOption } from '../../lib/placement';
import PlaceCombobox from './PlaceCombobox.vue';

/**
 * The orga's placement of one claim (#279). One row per non-revoked ticket
 * when the registration has tickets, else one row per seat. A claim that is
 * already partly placed arrives with its current places pre-filled and the
 * dialog submits the full set, because the registration-level pick path
 * replaces every booking of the claim. The claim's own current places are
 * selectable in addition to the free ones. Reused by the reseat dialog.
 *
 * A seated ticket row can be cleared (`canRelease` only): the ticket goes out
 * as `releaseAdmissionIds` and the backend frees its seat in the same save.
 *
 * `prefillPlaceId` (F3c, D-RES-04) is the place a tap on the plan chose: the
 * first row without a place takes it once the options are in. A place this
 * claim cannot have (another category, taken since the plan was drawn) or a
 * claim with a place on every row leaves the rows as they were and says why,
 * above them, instead of ignoring the tap.
 *
 * `rowMode` (a row ticket, ADR-0090 design §7.4): one row per ticket and no
 * extra seats; the places offered are the row's own, and a ticket moves only
 * onto a place no other ticket of the row is given in the same save. The
 * backend unbinds instead of releasing, so a cleared ticket's seat stays the
 * row's and two tickets can trade places in one save.
 */
type Claim = {
    id: string;
    registrantName: string | null;
    quantity: number;
    admissions: { id: string; holderName: string | null }[];
};

type Current = {
    placeId: string;
    ref: string;
    zone: string | null;
    category: string;
    admissionId: string | null;
};

const props = defineProps<{
    claim: Claim | null;
    canRelease: boolean;
    /** The place a tap on the plan chose, to put on the first free row. */
    prefillPlaceId?: string | null;
    /** A row ticket: its tickets only, its row's places only. */
    rowMode?: boolean;
}>();
const open = defineModel<boolean>('open', { default: false });

const http = useHttp<
    Record<string, never>,
    { places: PlaceOption[]; current: Current[] }
>({});
const places = ref<PlaceOption[]>([]);
const loading = ref(false);
const loadFailed = ref(false);

const rows = ref<(DialogRow & { label: string })[]>([]);
const current = ref<Current[]>([]);
const prefillNotice = ref<string | null>(null);
// The dialog is portalled; the form is the root that holds the invalid combobox.
const formRoot = ref<HTMLFormElement | null>(null);
const form = useForm<{
    assignments: { admissionId: string | null; placeId: string }[];
    releaseAdmissionIds: string[];
}>({
    assignments: [],
    releaseAdmissionIds: [],
});

// The refusal is keyed `placeIds`, which is no field of the form.
const placeIdsError = computed(
    () => (form.errors as Record<string, string | undefined>).placeIds,
);

const chosen = computed(() => rows.value.map((row) => row.placeId));
const releases = computed(() =>
    props.canRelease ? releasesOf(rows.value, current.value) : [],
);
const nothingToSave = computed(
    () =>
        (assignmentsOf(rows.value).length === 0 &&
            releases.value.length === 0) ||
        !hasChanges(rows.value, current.value),
);

/** A blanked seated ticket row would do nothing without release rights: keep its seat. */
function onPick(row: DialogRow, placeId: string): void {
    if (placeId === '' && !mayBlank(row, current.value, props.canRelease)) {
        return;
    }

    row.placeId = placeId;
}

/** A ticket row that holds a seat and may be cleared by this viewer. */
function clearable(row: DialogRow): boolean {
    return (
        props.canRelease &&
        row.kind === 'ticket' &&
        row.placeId !== '' &&
        current.value.some(
            (c: CurrentPlace) => c.admissionId === row.admissionId,
        )
    );
}

/** Put the place a tap on the plan chose on its row, or say why it cannot go there. */
function prefill(): void {
    prefillNotice.value = null;

    if (!props.prefillPlaceId) {
        return;
    }

    const { outcome, index } = prefillPlace(
        rows.value,
        props.prefillPlaceId,
        places.value,
    );

    if (outcome === 'filled' && index !== null) {
        rows.value[index].placeId = props.prefillPlaceId;
    } else if (outcome === 'not-offered') {
        prefillNotice.value = trans(
            'That place is not open to this person: it belongs to another category, or it has just been taken.',
        );
    } else if (outcome === 'no-empty-row') {
        prefillNotice.value = trans(
            'Every seat of this person has a place already. Clear one first to give them the place you chose.',
        );
    }
}

async function load(claim: Claim): Promise<void> {
    loading.value = true;
    loadFailed.value = false;
    prefillNotice.value = null;
    form.clearErrors();

    try {
        const body = await http.get(claimOptions(claim.id).url);
        current.value = body.current;

        // The claim's own seats are offered too, ahead of the free ones.
        const own: PlaceOption[] = body.current
            .filter((c) => !body.places.some((p) => p.id === c.placeId))
            .map((c) => ({
                id: c.placeId,
                ref: c.ref,
                label: c.ref,
                zone: c.zone,
                category: c.category,
            }));
        places.value = [...own, ...body.places];

        rows.value = buildRows(claim, current.value, props.rowMode).map(
            (row) => ({
                ...row,
                label:
                    row.kind === 'ticket'
                        ? (row.holderName ?? trans('Ticket without holder'))
                        : row.kind === 'extra'
                          ? trans('Extra seat :number', {
                                number: String(row.number),
                            })
                          : trans('Seat :number', {
                                number: String(row.number),
                            }),
            }),
        );

        prefill();
    } catch {
        loadFailed.value = true;
    } finally {
        loading.value = false;
    }
}

watch(
    () => [open.value, props.claim?.id] as const,
    ([isOpen]) => {
        if (isOpen && props.claim) {
            void load(props.claim);
        }
    },
    { immediate: true },
);

function submit(): void {
    if (!props.claim) {
        return;
    }

    form.assignments = assignmentsOf(rows.value);
    form.releaseAdmissionIds = releases.value;
    form.post(placeClaim(props.claim.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
        onError: () => void focusFirstInvalid(formRoot.value ?? undefined),
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-xl">
            <DialogHeader>
                <DialogTitle>{{
                    props.rowMode ? $t('Seats in the row') : $t('Assign seats')
                }}</DialogTitle>
                <DialogDescription>
                    {{ props.claim?.registrantName ?? '' }}
                </DialogDescription>
            </DialogHeader>

            <Skeleton v-if="loading" class="h-24 w-full" />
            <p v-else-if="loadFailed" role="alert" class="text-sm text-danger">
                {{ $t('Could not load the free seats.') }}
            </p>

            <form
                v-else
                ref="formRoot"
                class="flex flex-col gap-4"
                novalidate
                @submit.prevent="submit"
            >
                <p
                    v-if="prefillNotice !== null"
                    role="status"
                    class="text-sm text-warning-contrast"
                    data-test="prefill-notice"
                >
                    {{ prefillNotice }}
                </p>

                <div
                    v-for="(row, index) in rows"
                    :key="row.key"
                    class="flex flex-col gap-1.5"
                >
                    <Label :for="`place-${row.key}`">{{ row.label }}</Label>
                    <div class="flex items-center gap-2">
                        <PlaceCombobox
                            :id="`place-${row.key}`"
                            :model-value="row.placeId"
                            @update:model-value="onPick(row, $event)"
                            class="min-w-0 flex-1"
                            :places="places"
                            :disabled-ids="chosenElsewhere(chosen, index)"
                            :invalid="!!placeIdsError"
                        />
                        <Button
                            v-if="clearable(row)"
                            type="button"
                            variant="ghost"
                            size="sm"
                            @click="row.placeId = ''"
                        >
                            {{ $t('Release seat') }}
                        </Button>
                    </div>
                </div>
                <InputError :message="placeIdsError" />

                <div class="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="open = false"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="form.processing || nothingToSave"
                    >
                        {{ $t('Assign seats') }}
                    </Button>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
