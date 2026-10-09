<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Plus, X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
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
import CouponTabs from '../../../components/admin/CouponTabs.vue';
import {
    couponAudienceRuleLabel,
    couponKindLabel,
    couponStatusLabel,
    couponTargetKindLabel,
} from '../../../lib/labels';

/**
 * The coupon editor (coupons spec §9) — create when `coupon` is null. Kind,
 * value and limits; "what" through Platform's target directory (none =
 * everything the brand sells); "who" as event rules (none = anyone with the
 * code). A target the directory can no longer name stays listed as
 * "Unknown (kind · id)" until somebody removes it.
 */
type Editor = Konventix.Commerce.Data.CouponEditorData;
type Option = Konventix.Platform.Data.TargetOptionData;
type TargetRow = { kind: string; targetId: string; label: string | null };
type AudienceRow = { rule: string; eventId: string; label: string | null };

const props = defineProps<{
    coupon: Editor | null;
    brandName: string;
    kinds: string[];
    targetKinds: string[];
    audienceRules: string[];
    targetOptions: Option[];
    events: { id: string; name: string }[];
}>();

const form = useForm({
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
    targets: (props.coupon?.targets ?? []) as TargetRow[],
    audiences: (props.coupon?.audiences ?? []) as AudienceRow[],
});

useUnsavedChanges(() => form.isDirty);

const takesUnitCap = computed(() => form.kind !== 'amount_per_order');

const valueLabel = computed(() =>
    form.kind === 'percent'
        ? trans('Percent')
        : form.kind === 'target_price'
          ? trans('Price each')
          : trans('Amount'),
);

const pickKind = ref(props.targetKinds[0] ?? 'event');
const pickTarget = ref('');
const pickOptions = computed(() =>
    props.targetOptions.filter(
        (option) =>
            option.kind === pickKind.value &&
            !form.targets.some(
                (target) =>
                    target.kind === option.kind &&
                    target.targetId === option.id,
            ),
    ),
);

function addTarget(): void {
    const option = pickOptions.value.find((o) => o.id === pickTarget.value);

    if (!option) {
        return;
    }

    form.targets = [
        ...form.targets,
        { kind: option.kind, targetId: option.id, label: option.label },
    ];
    pickTarget.value = '';
}

function removeTarget(index: number): void {
    form.targets = form.targets.filter((_, i) => i !== index);
}

const pickRule = ref(props.audienceRules[0] ?? 'event_audience');
const pickEvent = ref('');

function addAudience(): void {
    const event = props.events.find((e) => e.id === pickEvent.value);

    if (!event) {
        return;
    }

    form.audiences = [
        ...form.audiences,
        { rule: pickRule.value, eventId: event.id, label: event.name },
    ];
    pickEvent.value = '';
}

function removeAudience(index: number): void {
    form.audiences = form.audiences.filter((_, i) => i !== index);
}

function display(kind: string, id: string, label: string | null): string {
    return (
        label ??
        trans('Unknown (:kind · :id)', {
            kind: couponTargetKindLabel(kind),
            id,
        })
    );
}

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

            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Discount') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2 sm:col-span-2">
                        <Label for="coupon-name">{{
                            $t('Name (shown to buyers)')
                        }}</Label>
                        <Input id="coupon-name" v-model="form.name" />
                        <p class="text-xs text-text-muted">
                            {{ $t('Shown to buyers next to their own codes.') }}
                        </p>
                        <InputError :message="form.errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="coupon-kind">{{ $t('Kind') }}</Label>
                        <select
                            id="coupon-kind"
                            v-model="form.kind"
                            class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                        >
                            <option
                                v-for="kind in props.kinds"
                                :key="kind"
                                :value="kind"
                            >
                                {{ couponKindLabel(kind) }}
                            </option>
                        </select>
                        <InputError :message="form.errors.kind" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="coupon-value">{{ valueLabel }}</Label>
                        <Input
                            id="coupon-value"
                            v-model="form.value"
                            inputmode="decimal"
                        />
                        <p
                            v-if="form.kind !== 'percent'"
                            class="text-xs text-text-muted"
                        >
                            {{
                                $t(
                                    'Taken from the price as shown: gross where prices show gross, net where they show net.',
                                )
                            }}
                        </p>
                        <InputError :message="form.errors.value" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="coupon-min-order">{{
                            $t('Minimum order (gross)')
                        }}</Label>
                        <Input
                            id="coupon-min-order"
                            v-model="form.minOrderGross"
                            inputmode="decimal"
                        />
                        <InputError :message="form.errors.minOrderGross" />
                    </div>
                    <div class="flex items-center gap-3 self-end">
                        <Checkbox
                            id="coupon-combinable"
                            :model-value="form.combinable"
                            @update:model-value="
                                (value: boolean | 'indeterminate') =>
                                    (form.combinable = value === true)
                            "
                        />
                        <Label for="coupon-combinable">{{
                            $t('Combines with other codes')
                        }}</Label>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Validity and limits') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-4 sm:grid-cols-2">
                    <DateTimeField
                        id="coupon-starts-at"
                        v-model="form.startsAt"
                        :label="$t('Valid from')"
                        :error="form.errors.startsAt"
                        required
                    />
                    <DateTimeField
                        id="coupon-ends-at"
                        v-model="form.endsAt"
                        :label="$t('Valid until')"
                        :hint="$t('Leave empty for no end.')"
                        :error="form.errors.endsAt"
                    />
                    <div class="grid gap-2">
                        <Label for="coupon-max-uses">{{
                            $t('Uses in total')
                        }}</Label>
                        <Input
                            id="coupon-max-uses"
                            v-model.number="form.maxUses"
                            type="number"
                            min="1"
                            :placeholder="$t('Unlimited')"
                        />
                        <InputError :message="form.errors.maxUses" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="coupon-max-per-person">{{
                            $t('Uses per person')
                        }}</Label>
                        <Input
                            id="coupon-max-per-person"
                            v-model.number="form.maxUsesPerPerson"
                            type="number"
                            min="1"
                            :placeholder="$t('Unlimited')"
                        />
                        <InputError :message="form.errors.maxUsesPerPerson" />
                    </div>
                    <div v-if="takesUnitCap" class="grid gap-2">
                        <Label for="coupon-max-units">{{
                            $t('Units per order')
                        }}</Label>
                        <Input
                            id="coupon-max-units"
                            v-model.number="form.maxUnitsPerOrder"
                            type="number"
                            min="1"
                            :placeholder="$t('Unlimited')"
                        />
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'The most expensive units are discounted first.',
                                )
                            }}
                        </p>
                        <InputError :message="form.errors.maxUnitsPerOrder" />
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('What it applies to') }}</CardTitle>
                </CardHeader>
                <CardContent class="flex flex-col gap-4">
                    <p
                        v-if="form.targets.length === 0"
                        class="text-sm text-text-muted"
                    >
                        {{
                            $t(
                                'No targets: the coupon applies to everything this brand sells.',
                            )
                        }}
                    </p>
                    <ul v-else class="flex flex-wrap gap-2">
                        <li
                            v-for="(target, index) in form.targets"
                            :key="`${target.kind}:${target.targetId}`"
                            class="flex items-center gap-2 rounded-full border border-border bg-surface-raised px-3 py-1 text-sm"
                        >
                            <span class="text-xs text-text-muted">{{
                                couponTargetKindLabel(target.kind)
                            }}</span>
                            <span
                                :class="
                                    target.label === null
                                        ? 'text-warning'
                                        : undefined
                                "
                                >{{
                                    display(
                                        target.kind,
                                        target.targetId,
                                        target.label,
                                    )
                                }}</span
                            >
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                class="size-5"
                                @click="removeTarget(index)"
                            >
                                <X class="size-3" />
                                <span class="sr-only">{{ $t('Remove') }}</span>
                            </Button>
                            <InputError
                                :message="errorFor(`targets.${index}.targetId`)"
                            />
                        </li>
                    </ul>
                    <div class="flex flex-wrap items-end gap-2">
                        <div class="grid gap-1">
                            <Label for="coupon-target-kind">{{
                                $t('Kind')
                            }}</Label>
                            <select
                                id="coupon-target-kind"
                                v-model="pickKind"
                                class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                            >
                                <option
                                    v-for="kind in props.targetKinds"
                                    :key="kind"
                                    :value="kind"
                                >
                                    {{ couponTargetKindLabel(kind) }}
                                </option>
                            </select>
                        </div>
                        <div class="grid min-w-56 gap-1">
                            <Label for="coupon-target">{{
                                $t('Target')
                            }}</Label>
                            <select
                                id="coupon-target"
                                v-model="pickTarget"
                                class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                            >
                                <option value="" disabled>
                                    {{ $t('Pick one…') }}
                                </option>
                                <option
                                    v-for="option in pickOptions"
                                    :key="option.id"
                                    :value="option.id"
                                >
                                    {{ option.label }}
                                </option>
                            </select>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="pickTarget === ''"
                            @click="addTarget"
                        >
                            <Plus class="size-4" />
                            {{ $t('Add') }}
                        </Button>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Who may use it') }}</CardTitle>
                </CardHeader>
                <CardContent class="flex flex-col gap-4">
                    <p
                        v-if="form.audiences.length === 0"
                        class="text-sm text-text-muted"
                    >
                        {{ $t('Anyone holding a code.') }}
                    </p>
                    <ul v-else class="flex flex-col gap-2">
                        <li
                            v-for="(audience, index) in form.audiences"
                            :key="`${audience.rule}:${audience.eventId}`"
                            class="flex items-center justify-between gap-3 rounded-surfaces-inset border border-border px-3 py-2 text-sm"
                        >
                            <span>
                                {{ couponAudienceRuleLabel(audience.rule) }}:
                                <span
                                    :class="
                                        audience.label === null
                                            ? 'text-warning'
                                            : undefined
                                    "
                                    >{{
                                        display(
                                            'event',
                                            audience.eventId,
                                            audience.label,
                                        )
                                    }}</span
                                >
                            </span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                class="size-5"
                                @click="removeAudience(index)"
                            >
                                <X class="size-3" />
                                <span class="sr-only">{{ $t('Remove') }}</span>
                            </Button>
                        </li>
                    </ul>
                    <p
                        v-if="form.audiences.length > 1"
                        class="text-xs text-text-muted"
                    >
                        {{ $t('Any one of these rules is enough.') }}
                    </p>
                    <div class="flex flex-wrap items-end gap-2">
                        <div class="grid gap-1">
                            <Label for="coupon-audience-rule">{{
                                $t('Rule')
                            }}</Label>
                            <select
                                id="coupon-audience-rule"
                                v-model="pickRule"
                                class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                            >
                                <option
                                    v-for="rule in props.audienceRules"
                                    :key="rule"
                                    :value="rule"
                                >
                                    {{ couponAudienceRuleLabel(rule) }}
                                </option>
                            </select>
                        </div>
                        <div class="grid min-w-56 gap-1">
                            <Label for="coupon-audience-event">{{
                                $t('Event')
                            }}</Label>
                            <select
                                id="coupon-audience-event"
                                v-model="pickEvent"
                                class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                            >
                                <option value="" disabled>
                                    {{ $t('Pick one…') }}
                                </option>
                                <option
                                    v-for="event in props.events"
                                    :key="event.id"
                                    :value="event.id"
                                >
                                    {{ event.name }}
                                </option>
                            </select>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="pickEvent === ''"
                            @click="addAudience"
                        >
                            <Plus class="size-4" />
                            {{ $t('Add') }}
                        </Button>
                    </div>
                </CardContent>
            </Card>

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
