<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import PersonName from '@/components/PersonName.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useDataTable } from '@/composables/useDataTable';
import type { DataTableFilters, Paginated } from '@/composables/useDataTable';
import {
    disable as disableCode,
    index as codesIndex,
} from '@/routes/admin/coupons/codes';
import CouponCodeMakers from '../../../components/admin/CouponCodeMakers.vue';
import CouponIssueCard from '../../../components/admin/CouponIssueCard.vue';
import CouponTabs from '../../../components/admin/CouponTabs.vue';

/**
 * A coupon's codes (coupons spec §9): a shared code, generated single-use
 * codes with their CSV, and personal codes issued to accounts, pasted
 * addresses or an event's people. Issuing runs in the background; the
 * table fills as the batches land.
 */
type CodeRow = Konventix.Commerce.Data.CouponCodeRowData;

const props = defineProps<{
    coupon: { id: string; name: string; brandName: string; status: string };
    codes: Paginated<CodeRow>;
    events: { id: string; name: string }[];
    filters: { search: string | null };
}>();

const { filters, setSearch, setPage } = useDataTable(
    () => codesIndex(props.coupon.id).url,
    { ...props.filters } as DataTableFilters,
);

const columns: ColumnDef<CodeRow>[] = [
    col.text<CodeRow>('code', { label: trans('Code'), mono: true }),
    col.custom<CodeRow>('owner', {
        label: trans('Owner'),
        cell: (row) =>
            row.personal
                ? h('span', { class: 'flex flex-col' }, [
                      h(PersonName, {
                          name: row.ownerName,
                          username: row.ownerUsername,
                          fallback: trans('Unknown account'),
                      }),
                      row.ownerEmail
                          ? h(
                                'span',
                                { class: 'text-xs text-text-muted' },
                                row.ownerEmail,
                            )
                          : null,
                  ])
                : h(
                      'span',
                      { class: 'text-text-muted' },
                      trans('Anyone with the code'),
                  ),
    }),
    col.custom<CodeRow>('uses', {
        label: trans('Uses'),
        cell: (row) =>
            h(
                'span',
                { class: 'tabular-nums' },
                row.maxUses === null
                    ? String(row.uses)
                    : `${row.uses} / ${row.maxUses}`,
            ),
    }),
    col.badge<CodeRow>('disabled', {
        label: trans('Status'),
        variant: (row) => (row.disabled ? 'outline' : 'secondary'),
        text: (row) => (row.disabled ? trans('Switched off') : trans('Active')),
    }),
    col.custom<CodeRow>('switch', {
        label: '',
        cell: (row) =>
            row.disabled
                ? ''
                : h(
                      Button,
                      {
                          size: 'sm',
                          variant: 'ghost',
                          onClick: () =>
                              router.post(
                                  disableCode({
                                      coupon: props.coupon.id,
                                      code: row.id,
                                  }).url,
                                  {},
                                  { preserveScroll: true },
                              ),
                      },
                      () => trans('Switch off'),
                  ),
    }),
];

const pagination = computed(() => ({
    currentPage: props.codes.current_page,
    lastPage: props.codes.last_page,
    total: props.codes.total,
    from: props.codes.from,
    to: props.codes.to,
}));
</script>

<template>
    <Head :title="$t('Codes — :name', { name: props.coupon.name })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.coupon.name"
            :description="
                $t('Coupon of :brand', { brand: props.coupon.brandName })
            "
        />
        <CouponTabs :coupon-id="props.coupon.id" current="codes" />

        <CouponCodeMakers :coupon-id="props.coupon.id" />

        <CouponIssueCard :coupon-id="props.coupon.id" :events="props.events" />

        <div class="flex flex-col gap-3">
            <Input
                :model-value="filters.search ?? ''"
                :placeholder="$t('Search code…')"
                class="max-w-64"
                @update:model-value="
                    (value: string | number | null) =>
                        setSearch(String(value ?? ''))
                "
            />
            <DataTable
                data-test="coupon-codes-table"
                :columns="columns"
                :data="props.codes.data"
                :row-count="props.codes.total"
                :pagination="pagination"
                :get-row-id="(row: CodeRow) => row.id"
                :items-label="$t('codes')"
                :empty="{ message: $t('No codes yet.') }"
                @update:page="setPage"
            />
        </div>
    </div>
</template>
