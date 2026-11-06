<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';

import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';

import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/composables/useConfirm';
import { focusFirstInvalid } from '@/composables/useFormField';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { toInstant, toLocalDateTimeInput } from '@/lib/datetime';
import {
    archive as archiveCoupon,
    disable as disableCoupon,
    enable as enableCoupon,
    index as couponsIndex,
    store as storeCoupon,
    update as updateCoupon,
} from '@/routes/admin/coupons';
import CouponAudiencesCard from '../../../components/admin/CouponAudiencesCard.vue';
import CouponDiscountCard from '../../../components/admin/CouponDiscountCard.vue';
import type { CouponFormFields } from '../../../components/admin/couponEditor';
import CouponLimitsCard from '../../../components/admin/CouponLimitsCard.vue';
import CouponTabs from '../../../components/admin/CouponTabs.vue';
import CouponTargetsCard from '../../../components/admin/CouponTargetsCard.vue';
import { couponStatusLabel } from '../../../lib/labels';

/**
 * The coupon editor (coupons spec §9) — create when `coupon` is null. Kind,
 * value and limits; "what" through Platform's target directory (none =
 * everything the brand sells); "who" as event rules (none = anyone with the
 * code). A target the directory can no longer name stays listed as
 * "Unknown (kind · id)" until somebody removes it.
 */
type Editor = Konventix.Commerce.Data.CouponEditorData;
type Option = Konventix.Platform.Data.TargetOptionData;

const props = defineProps<{
    coupon: Editor | null;
    brandName: string;
    kinds: string[];
    targetKinds: string[];
    audienceRules: string[];
    targetOptions: Option[];
    events: { id: string; name: string }[];
}>();

const form = useForm<CouponFormFields>({
    name: props.coupon?.name ?? '',
    kind: props.coupon?.kind ?? 'percent',
    value: props.coupon?.value ?? '',
    combinable: props.coupon?.combinable ?? true,
    startsAt: toLocalDateTimeInput(
        props.coupon?.startsAt ?? new Date().toISOString(),
    ),
    endsAt: toLocalDateTimeInput(props.coupon?.endsAt ?? null),
    minOrderGross: props.coupon?.minOrderGross ?? '',
    maxUses: props.coupon?.maxUses ?? null,
    maxUsesPerPerson: props.coupon?.maxUsesPerPerson ?? null,
    maxUnitsPerOrder: props.coupon?.maxUnitsPerOrder ?? null,
    targets: props.coupon?.targets ?? [],
    audiences: props.coupon?.audiences ?? [],
});

useUnsavedChanges(() => form.isDirty);

const takesUnitCap = computed(() => form.kind !== 'amount_per_order');

function errorFor(path: string): string | undefined {
    return (form.errors as Record<string, string>)[path];
}

function submit(): void {
    const transformed = form.transform((data) => ({
        ...data,
        startsAt: toInstant(data.startsAt),
        endsAt: toInstant(data.endsAt),
        minOrderGross: data.minOrderGross === '' ? null : data.minOrderGross,
        maxUnitsPerOrder: takesUnitCap.value ? data.maxUnitsPerOrder : null,
        targets: data.targets.map((t) => ({
            kind: t.kind,
            targetId: t.targetId,
        })),
        audiences: data.audiences.map((a) => ({
            rule: a.rule,
            eventId: a.eventId,
        })),
    }));

    const options = {
        preserveScroll: true,
        onError: () => focusFirstInvalid(),
    };

    if (props.coupon === null) {
        transformed.post(storeCoupon().url, options);
    } else {
        transformed.put(updateCoupon(props.coupon.id).url, options);
    }
}

const ask = useConfirm();

async function archive(): Promise<void> {
    if (props.coupon === null) {
        return;
    }

    if (
        !(await ask({
            title: trans('Archive “:name”? Its codes stop working.', {
                name: props.coupon.name,
            }),
            confirmLabel: trans('Archive'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.post(archiveCoupon(props.coupon.id).url);
}

function toggle(): void {
    if (props.coupon === null) {
        return;
    }

    router.post(
        props.coupon.status === 'switched_off'
            ? enableCoupon(props.coupon.id).url
            : disableCoupon(props.coupon.id).url,
        {},
        { preserveScroll: true },
    );
}
</script>

<template>
    <Head :title="props.coupon?.name ?? $t('New coupon')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.coupon?.name ?? $t('New coupon')"
            :description="$t('Coupon of :brand', { brand: props.brandName })"
        >
            <Button variant="ghost" as-child>
                <Link :href="couponsIndex().url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All coupons') }}
                </Link>
            </Button>
            <template v-if="props.coupon !== null">
                <Badge variant="outline">{{
                    couponStatusLabel(props.coupon.status)
                }}</Badge>
                <Button
                    v-if="props.coupon.status !== 'archived'"
                    variant="outline"
                    @click="toggle"
                >
                    {{
                        props.coupon.status === 'switched_off'
                            ? $t('Switch on')
                            : $t('Switch off')
                    }}
                </Button>
                <Button
                    v-if="props.coupon.status !== 'archived'"
                    variant="ghost"
                    @click="archive"
                >
                    {{ $t('Archive') }}
                </Button>
            </template>
        </AdminPageHeader>

        <CouponTabs
            v-if="props.coupon !== null"
            :coupon-id="props.coupon.id"
            current="settings"
        />

        <form class="flex flex-col gap-6" novalidate @submit.prevent="submit">
            <InputError :message="errorFor('brand')" />

            <CouponDiscountCard :coupon-form="form" :kinds="props.kinds" />

            <CouponLimitsCard :coupon-form="form" />

            <CouponTargetsCard
                :coupon-form="form"
                :target-kinds="props.targetKinds"
                :target-options="props.targetOptions"
            />

            <CouponAudiencesCard
                :coupon-form="form"
                :audience-rules="props.audienceRules"
                :events="props.events"
            />

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="form.processing">
                    {{ props.coupon === null ? $t('Create') : $t('Save') }}
                </Button>
                <span
                    v-if="form.isDirty"
                    role="status"
                    class="text-sm text-warning"
                    >{{ $t('Unsaved changes') }}</span
                >
            </div>
        </form>
    </div>
</template>
