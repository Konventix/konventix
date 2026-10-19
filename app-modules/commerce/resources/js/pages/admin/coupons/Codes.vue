<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Download, X } from '@lucide/vue';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useDataTable } from '@/composables/useDataTable';
import type { DataTableFilters } from '@/composables/useDataTable';
import {
    csv as codesCsv,
    disable as disableCode,
    generate as generateCodes,
    index as codesIndex,
    issue as issueCodes,
    store as storeCode,
} from '@/routes/admin/coupons/codes';
import CouponRecipientSearch from '../../../components/admin/CouponRecipientSearch.vue';
import type { RecipientHit } from '../../../components/admin/CouponRecipientSearch.vue';
import CouponTabs from '../../../components/admin/CouponTabs.vue';

/**
 * A coupon's codes (coupons spec §9): a shared code, generated single-use
 * codes with their CSV, and personal codes issued to accounts, pasted
 * addresses or an event's people. Issuing runs in the background; the
 * table fills as the batches land.
 */
type CodeRow = Konventix.Commerce.Data.CouponCodeRowData;

interface PaginatedCodes {
    data: CodeRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    coupon: { id: string; name: string; brandName: string; status: string };
    codes: PaginatedCodes;
    events: { id: string; name: string }[];
    filters: { search: string | null };
}>();

const { filters, setSearch, setPage } = useDataTable(
    () => codesIndex(props.coupon.id).url,
    { ...props.filters } as DataTableFilters,
);

const shared = useForm({ code: '', maxUses: null as number | null });

function addShared(): void {
    shared.post(storeCode(props.coupon.id).url, {
        preserveScroll: true,
        onSuccess: () => shared.reset(),
    });
}

const generated = useForm({ count: 50 });

function generate(): void {
    generated.post(generateCodes(props.coupon.id).url, {
        preserveScroll: true,
    });
}

const picked = ref<RecipientHit[]>([]);
const issue = useForm({
    userIds: [] as string[],
    emails: '',
    eventIds: [] as string[],
    notify: false,
});

function pick(hit: RecipientHit): void {
    if (!picked.value.some((p) => p.id === hit.id)) {
        picked.value = [...picked.value, hit];
    }
}

function unpick(id: string): void {
    picked.value = picked.value.filter((p) => p.id !== id);
}

function toggleEvent(id: string, on: boolean): void {
    issue.eventIds = on
        ? [...issue.eventIds, id]
        : issue.eventIds.filter((e) => e !== id);
}

function issueCodesNow(): void {
    issue
        .transform((data) => ({
            ...data,
            userIds: picked.value.map((p) => p.id),
        }))
        .post(issueCodes(props.coupon.id).url, {
            preserveScroll: true,
            onSuccess: () => {
                issue.reset();
                picked.value = [];
            },
        });
}

const recipientsError = computed(
    () => (issue.errors as Record<string, string>).recipients,
);

const columns: ColumnDef<CodeRow>[] = [
    col.text<CodeRow>('code', { label: trans('Code'), mono: true }),
    col.custom<CodeRow>('owner', {
        label: trans('Owner'),
        cell: (row) =>
            row.personal
                ? h('span', { class: 'flex flex-col' }, [
                      h('span', {}, row.ownerName ?? trans('Unknown account')),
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

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <Card class="min-w-0">
                <CardHeader>
                    <CardTitle>{{ $t('Shared code') }}</CardTitle>
                </CardHeader>
                <CardContent>
                    <form
                        class="flex flex-wrap items-end gap-3"
                        @submit.prevent="addShared"
                    >
                        <div class="grid gap-2">
                            <Label for="shared-code">{{ $t('Code') }}</Label>
                            <Input
                                id="shared-code"
                                v-model="shared.code"
                                class="uppercase"
                            />
                            <InputError :message="shared.errors.code" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="shared-max">{{
                                $t('Uses of this code')
                            }}</Label>
                            <Input
                                id="shared-max"
                                v-model.number="shared.maxUses"
                                type="number"
                                min="1"
                                class="w-28"
                                :placeholder="$t('Unlimited')"
                            />
                            <InputError :message="shared.errors.maxUses" />
                        </div>
                        <Button type="submit" :disabled="shared.processing">{{
                            $t('Add')
                        }}</Button>
                    </form>
                </CardContent>
            </Card>

            <Card class="min-w-0">
                <CardHeader>
                    <CardTitle>{{ $t('Single-use codes') }}</CardTitle>
                </CardHeader>
                <CardContent class="flex flex-wrap items-end gap-3">
                    <form
                        class="flex items-end gap-3"
                        @submit.prevent="generate"
                    >
                        <div class="grid gap-2">
                            <Label for="generate-count">{{
                                $t('How many')
                            }}</Label>
                            <Input
                                id="generate-count"
                                v-model.number="generated.count"
                                type="number"
                                min="1"
                                max="1000"
                                class="w-28"
                            />
                            <InputError :message="generated.errors.count" />
                        </div>
                        <Button
                            type="submit"
                            :disabled="generated.processing"
                            >{{ $t('Generate') }}</Button
                        >
                    </form>
                    <Button variant="outline" as-child>
                        <a :href="codesCsv(props.coupon.id).url">
                            <Download class="size-4" />
                            {{ $t('Export CSV') }}
                        </a>
                    </Button>
                </CardContent>
            </Card>
        </div>

        <Card>
            <CardHeader>
                <CardTitle>{{ $t('Personal codes') }}</CardTitle>
            </CardHeader>
            <CardContent>
                <form
                    class="flex flex-col gap-4"
                    @submit.prevent="issueCodesNow"
                >
                    <p class="text-sm text-text-muted">
                        {{
                            $t(
                                'Each person gets a code of their own, bound to their account. Only issue to past customers or people who agreed to hear from you.',
                            )
                        }}
                    </p>
                    <div class="grid gap-2">
                        <Label for="issue-search">{{ $t('Accounts') }}</Label>
                        <CouponRecipientSearch
                            id="issue-search"
                            :coupon-id="props.coupon.id"
                            @pick="pick"
                        />
                        <ul
                            v-if="picked.length > 0"
                            class="flex flex-wrap gap-2"
                        >
                            <li
                                v-for="person in picked"
                                :key="person.id"
                                class="flex items-center gap-2 rounded-full border border-border bg-surface-raised px-3 py-1 text-sm"
                            >
                                {{ person.name }}
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="size-5"
                                    @click="unpick(person.id)"
                                >
                                    <X class="size-3" />
                                    <span class="sr-only">{{
                                        $t('Remove :name', {
                                            name: person.name,
                                        })
                                    }}</span>
                                </Button>
                            </li>
                        </ul>
                    </div>
                    <div class="grid gap-2">
                        <Label for="issue-emails">{{
                            $t('E-mail addresses')
                        }}</Label>
                        <Textarea
                            id="issue-emails"
                            v-model="issue.emails"
                            rows="4"
                        />
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'One per line or separated by commas. Addresses without an account are listed afterwards, not invited.',
                                )
                            }}
                        </p>
                    </div>
                    <fieldset v-if="props.events.length > 0" class="grid gap-2">
                        <legend class="text-sm font-medium">
                            {{ $t('Everyone who belongs to') }}
                        </legend>
                        <label
                            v-for="event in props.events"
                            :key="event.id"
                            class="flex items-center gap-2 text-sm"
                        >
                            <Checkbox
                                :model-value="issue.eventIds.includes(event.id)"
                                @update:model-value="
                                    (value: boolean | 'indeterminate') =>
                                        toggleEvent(event.id, value === true)
                                "
                            />
                            {{ event.name }}
                        </label>
                    </fieldset>
                    <label class="flex items-center gap-2 text-sm">
                        <Checkbox
                            :model-value="issue.notify"
                            @update:model-value="
                                (value: boolean | 'indeterminate') =>
                                    (issue.notify = value === true)
                            "
                        />
                        {{ $t('Notify recipients') }}
                    </label>
                    <InputError :message="recipientsError" />
                    <div>
                        <Button type="submit" :disabled="issue.processing">{{
                            $t('Issue codes')
                        }}</Button>
                    </div>
                </form>
            </CardContent>
        </Card>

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
