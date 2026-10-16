<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { h, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import { Badge } from '@/components/ui/badge';
import PlaceClaimDialog from '../../../components/seating/PlaceClaimDialog.vue';

/**
 * Seat claims of one event that still need an orga's hand (#279): not placed
 * at all, or placed with fewer seats than the claim is entitled to. The row
 * action opens the placement dialog (needs `resources.book-on-behalf`).
 */
type ClaimRow = {
    id: string;
    registrationId: string;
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

function openDialog(claim: ClaimRow): void {
    selected.value = claim;
    dialogOpen.value = true;
}

const columns: ColumnDef<ClaimRow>[] = [
    col.custom<ClaimRow>('registrantName', {
        label: trans('Person'),
        cell: (claim) =>
            h('span', { class: 'inline-flex items-center gap-2' }, [
                h('span', claim.registrantName ?? '—'),
                claim.partial
                    ? h(Badge, { variant: 'outline' }, () => trans('partial'))
                    : null,
            ]),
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
        />
    </div>
</template>
