<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import InputError from '@/components/InputError.vue';
import PersonName from '@/components/PersonName.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useDataTable } from '@/composables/useDataTable';
import type { DataTableFilters, Paginated } from '@/composables/useDataTable';
import { formatMoney } from '@/lib/money';
import {
    giveBack as giveBackRoute,
    index as redemptionsIndex,
} from '@/routes/admin/coupons/redemptions';
import CouponTabs from '../../../components/admin/CouponTabs.vue';
import { couponRedemptionStateLabel } from '../../../lib/labels';

/**
 * A coupon's uses (coupons spec §9, §7): order, person, amount and state;
 * a used one can be given back with a reason — the row stays, audited.
 */
type Row = Konventix.Commerce.Data.CouponRedemptionRowData;

const props = defineProps<{
    coupon: { id: string; name: string; brandName: string; status: string };
    redemptions: Paginated<Row>;
}>();

const { setPage } = useDataTable(
    () => redemptionsIndex(props.coupon.id).url,
    {} as DataTableFilters,
);

const giving = ref<Row | null>(null);
const form = useForm({ reason: '' });

function submitGiveBack(): void {
    if (giving.value === null) {
        return;
    }

    form.post(
        giveBackRoute({ coupon: props.coupon.id, redemption: giving.value.id })
            .url,
        {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                giving.value = null;
            },
        },
    );
}

const columns: ColumnDef<Row>[] = [
    col.date<Row>('createdAt', { label: trans('When') }),
    col.text<Row>('code', { label: trans('Code'), mono: true }),
    col.custom<Row>('payer', {
        label: trans('Person'),
        cell: (row) =>
            h(PersonName, {
                name: row.payerName,
                username: row.payerUsername,
                fallback: trans('Unknown account'),
            }),
    }),
    col.custom<Row>('order', {
        label: trans('Order'),
        cell: (row) =>
            row.orderUrl === null
                ? h(
                      'span',
                      { class: 'text-text-muted' },
                      trans('Not ordered yet'),
                  )
                : h(Link, { href: row.orderUrl, class: 'underline' }, () =>
                      trans('Open order'),
                  ),
    }),
    col.custom<Row>('amount', {
        label: trans('Discount'),
        cell: (row) =>
            h(
                'span',
                { class: 'tabular-nums' },
                formatMoney(row.discountGross, row.currency),
            ),
    }),
    col.custom<Row>('state', {
        label: trans('State'),
        cell: (row) =>
            h('span', { class: 'flex flex-col' }, [
                h('span', {}, couponRedemptionStateLabel(row.state)),
                row.releasedReason
                    ? h(
                          'span',
                          { class: 'text-xs text-text-muted' },
                          row.releasedReason,
                      )
                    : null,
            ]),
    }),
    col.custom<Row>('give', {
        label: '',
        cell: (row) =>
            row.canGiveBack
                ? h(
                      Button,
                      {
                          size: 'sm',
                          variant: 'ghost',
                          onClick: () => (giving.value = row),
                      },
                      () => trans('Give use back'),
                  )
                : '',
    }),
];

const pagination = computed(() => ({
    currentPage: props.redemptions.current_page,
    lastPage: props.redemptions.last_page,
    total: props.redemptions.total,
    from: props.redemptions.from,
    to: props.redemptions.to,
}));
</script>

<template>
    <Head :title="$t('Redemptions — :name', { name: props.coupon.name })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.coupon.name"
            :description="
                $t('Coupon of :brand', { brand: props.coupon.brandName })
            "
        />
        <CouponTabs :coupon-id="props.coupon.id" current="redemptions" />

        <DataTable
            data-test="coupon-redemptions-table"
            :columns="columns"
            :data="props.redemptions.data"
            :row-count="props.redemptions.total"
            :pagination="pagination"
            :get-row-id="(row: Row) => row.id"
            :items-label="$t('redemptions')"
            :empty="{ message: $t('Nobody has used this coupon yet.') }"
            @update:page="setPage"
        />

        <Dialog
            :open="giving !== null"
            @update:open="
                (value: boolean) => {
                    if (!value) {
                        giving = null;
                        form.reset();
                    }
                }
            "
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{ $t('Give this use back?') }}</DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                'The code can be used once more. The order keeps its discount.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>
                <form
                    class="flex flex-col gap-3"
                    @submit.prevent="submitGiveBack"
                >
                    <Label for="give-back-reason">{{ $t('Reason') }}</Label>
                    <Textarea
                        id="give-back-reason"
                        v-model="form.reason"
                        rows="3"
                    />
                    <InputError :message="form.errors.reason" />
                    <DialogFooter>
                        <Button type="submit" :disabled="form.processing">{{
                            $t('Give use back')
                        }}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
