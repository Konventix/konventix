<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { ref, watch } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import EventPlanEmbed from '../../../components/plan/EventPlanEmbed.vue';
import PlaceAssignControl from '../../../components/seating/PlaceAssignControl.vue';
import PlaceClaimDialog from '../../../components/seating/PlaceClaimDialog.vue';

/**
 * Seat claims of one event that still need an orga's hand (#279): not placed
 * at all, or placed with fewer seats than the claim is entitled to. The row
 * action opens the placement dialog (needs `resources.book-on-behalf`).
 *
 * Above the table sits the organiser's plan (F3c, D-RES-04): the same turnable
 * view as the plan view page, with viewpoints and saved views, remembered per
 * device under its own key. A tap on a free place opens its details with
 * "Give this place to …"; "Assign this place…" opens the same placement dialog
 * as the row action, with that place on the person's first free row — the
 * dialog and the server stay the one way a seat is assigned. A place somebody
 * holds shows its holder, as far as the viewer may know it, like the plan view
 * page. The table, the dialog's combobox and the plan's own place list are the
 * keyboard and screen reader path; the plan adds nothing the table cannot do.
 */
type ClaimRow = {
    id: string;
    registrationId: string;
    registrationUrl: string | null;
    registrantName: string | null;
    quantity: number;
    seatingMode: 'pick' | 'assign';
    categoryNames: string[];
    createdAt: string | null;
    partial: boolean;
    admissions: { id: string; holderName: string | null }[];
};

const props = defineProps<{
    event: { id: string; name: string | null };
    claims: ClaimRow[];
    canPlace: boolean;
    canRelease: boolean;
}>();

const dialogOpen = ref(false);
const selected = ref<ClaimRow | null>(null);
/** The place a tap on the plan chose; none when the dialog came from a row. */
const prefillPlaceId = ref<string | null>(null);
/** The person the plan's "Give this place to" has chosen; kept from one tap to the next. */
const chosenClaimId = ref('');
const plan = ref<InstanceType<typeof EventPlanEmbed> | null>(null);

function openDialog(claim: ClaimRow): void {
    selected.value = claim;
    prefillPlaceId.value = null;
    dialogOpen.value = true;
}

function assignPlace(claimId: string, placeId: string): void {
    const claim = props.claims.find((row) => row.id === claimId);

    if (claim === undefined) {
        return;
    }

    selected.value = claim;
    prefillPlaceId.value = placeId;
    dialogOpen.value = true;
}

// The plan shows who holds what: ask again as soon as the dialog is done.
watch(dialogOpen, (isOpen) => {
    if (!isOpen) {
        void plan.value?.refreshOccupancy();
    }
});

const columns: ColumnDef<ClaimRow>[] = [
    col.primary<ClaimRow>('registrantName', {
        label: trans('Person'),
        href: (claim) => claim.registrationUrl,
        text: (claim) => claim.registrantName ?? '—',
        sub: (claim) => (claim.partial ? trans('partial') : null),
    }),
    col.text<ClaimRow>('categoryNames', {
        label: trans('Categories'),
        muted: true,
        text: (claim) => claim.categoryNames.join(', '),
    }),
    col.number<ClaimRow>('quantity', { label: trans('Seats') }),
    col.badge<ClaimRow>('seatingMode', {
        label: trans('Mode'),
        variant: () => 'outline',
        text: (claim) =>
            claim.seatingMode === 'pick'
                ? trans('Picks their own')
                : trans('Organiser assigns'),
    }),
    col.date<ClaimRow>('createdAt', { label: trans('Since'), style: 'date' }),
    col.actions<ClaimRow>(
        (claim) =>
            props.canPlace
                ? [
                      {
                          label: trans('Assign seat'),
                          ariaLabel: trans('Assign seats for :name', {
                              name:
                                  claim.registrantName ?? claim.registrationId,
                          }),
                          inline: true,
                          onSelect: () => openDialog(claim),
                      },
                  ]
                : [],
        { label: (claim) => claim.registrantName ?? claim.registrationId },
    ),
];
</script>

<template>
    <Head :title="$t('Without a seat')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Without a seat')"
            :description="props.event.name ?? ''"
        />

        <section
            v-if="props.claims.length > 0"
            class="flex flex-col gap-3"
            aria-labelledby="unplaced-plan-heading"
            data-test="unplaced-plan"
        >
            <div class="flex flex-col gap-1">
                <h2 id="unplaced-plan-heading" class="text-lg font-medium">
                    {{ $t('Pick a place on the plan') }}
                </h2>
                <p class="text-sm text-text-muted">
                    {{
                        props.canPlace
                            ? $t(
                                  'Tap a free place, choose who gets it and confirm in the dialog. The table below does the same by name.',
                              )
                            : $t(
                                  'The plan shows who holds which place. You cannot assign seats with your access.',
                              )
                    }}
                </p>
            </div>

            <EventPlanEmbed
                ref="plan"
                :event-id="props.event.id"
                surface="assign"
                preset-actions
                legend
                list
            >
                <template #place-actions="{ place, occupancy }">
                    <PlaceAssignControl
                        v-model:claim-id="chosenClaimId"
                        :claims="props.claims"
                        :state="occupancy?.state"
                        :can-place="props.canPlace"
                        @assign="
                            (claimId: string) => assignPlace(claimId, place.id)
                        "
                    />
                </template>
            </EventPlanEmbed>
        </section>

        <DataTable
            data-test="unplaced-table"
            :columns="columns"
            :data="props.claims"
            :get-row-id="(claim: ClaimRow) => claim.id"
            :empty="{ message: $t('Every claim has a seat.') }"
        />

        <PlaceClaimDialog
            v-model:open="dialogOpen"
            :claim="selected"
            :can-release="props.canRelease"
            :prefill-place-id="prefillPlaceId"
        />
    </div>
</template>
