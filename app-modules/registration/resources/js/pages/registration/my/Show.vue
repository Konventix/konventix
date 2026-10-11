<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/datetime';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { show as showEvent } from '@/routes/event';
import { index as myRegistrations } from '@/routes/registration/mine';
import {
    grantKindLabel,
    paymentStatusLabel,
    registrationStatusLabel,
} from '../../../lib/labels';

/**
 * One of the registrant's own registrations. Deliberately a record rather
 * than a console: it shows what was agreed and what state it is in, and
 * offers no action but one — "Pay now", when the payment time of a
 * confirmed registration ran out (ADR-0081) — because every other action a registrant has over a confirmed
 * registration — amendment, transfer, cancellation (ADR-0036) — is an
 * organizer-side Action with no self-service path yet. A button that opened
 * a support ticket in disguise would be worse than none.
 *
 * What it cost is not this module's to know either: Commerce contributes it
 * through the `registration.mine.show` slot (ADR-0003 enforcement point 3),
 * which is also how the pay link and the invoice PDF reach the person who
 * owes for them.
 *
 * The heading is the event's name, linked to the event's page when the
 * summary knows the slug (Task 17c) — hand-rolled rather than `Heading`,
 * whose title is a string, with the same classes so the two read alike.
 */
type SlotContribution = {
    module: string;
    component: string;
    props: Record<string, unknown>;
};
type Registration = Konventix.Registration.Data.MyRegistrationData;

type Billing = {
    recipientName: string;
    email: string | null;
    addressLine: string | null;
    postalCode: string | null;
    city: string | null;
    countryCode: string | null;
    vatId: string | null;
};

type Grant = {
    kind: string;
    role: string;
    quantity: number;
};

const props = defineProps<{
    registration: Registration;
    billing: Billing | null;
    grants: Grant[];
    slots: SlotContribution[];
    payAgainUrl: string | null;
}>();

const statusTone: Record<string, string> = {
    confirmed: 'bg-success/15 text-success',
    approved: 'bg-success/15 text-success',
    rejected: 'bg-danger/15 text-danger',
    cancelled: 'bg-danger/15 text-danger',
    submitted: 'bg-subtle text-text',
};

const paymentTone: Record<string, string> = {
    paid: 'bg-success/15 text-success',
    overdue: 'bg-danger/15 text-danger',
    pending: 'bg-warning/15 text-warning-contrast',
};

/**
 * The timeline's two timestamps are instants with an offset (ADR-0027) and
 * are shown in the reader's own zone — the event's wall-clock times on the
 * landing page are a different thing and stay printed as promised.
 */
const submittedLabel = computed(() =>
    formatDateTime(props.registration.submittedAt),
);
const confirmedLabel = computed(() =>
    formatDateTime(props.registration.confirmedAt),
);
</script>

<template>
    <Head :title="props.registration.eventName" />

    <div class="mx-auto flex w-full max-w-3xl flex-col gap-8 px-4 py-6">
        <div>
            <Link
                :href="myRegistrations().url"
                class="mb-4 inline-flex items-center gap-2 text-sm text-text-muted hover:text-text"
            >
                <ArrowLeft class="size-4" />
                {{ $t('My registrations') }}
            </Link>

            <header class="mb-8 space-y-0.5">
                <h1 class="text-xl font-semibold tracking-tight">
                    <Link
                        v-if="props.registration.eventSlug"
                        :href="showEvent(props.registration.eventSlug).url"
                        class="underline-offset-4 hover:underline"
                    >
                        {{ props.registration.eventName }}
                    </Link>
                    <template v-else>
                        {{ props.registration.eventName }}
                    </template>
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{ props.registration.typeName }}
                </p>
            </header>

            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="rounded-controls-pill edge-controls-flat px-2 py-0.5 text-xs font-medium capitalize shadow-controls-flat"
                    :class="
                        statusTone[props.registration.status] ??
                        'bg-subtle text-text'
                    "
                >
                    {{ registrationStatusLabel(props.registration.status) }}
                </span>
                <span
                    v-if="props.registration.paymentStatus !== 'none'"
                    class="rounded-controls-pill edge-controls-flat px-2 py-0.5 text-xs font-medium capitalize shadow-controls-flat"
                    :class="
                        paymentTone[props.registration.paymentStatus] ??
                        'bg-subtle text-text'
                    "
                >
                    {{ paymentStatusLabel(props.registration.paymentStatus) }}
                </span>
            </div>
        </div>

        <section class="flex flex-col gap-2" aria-labelledby="registration-log">
            <h2 id="registration-log" class="text-lg font-medium">
                {{ $t('Timeline') }}
            </h2>
            <dl class="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[10rem_1fr]">
                <dt class="text-text-muted">{{ $t('Submitted') }}</dt>
                <dd>
                    <time :datetime="props.registration.submittedAt">
                        {{ submittedLabel }}
                    </time>
                </dd>
                <template v-if="props.registration.confirmedAt">
                    <dt class="text-text-muted">{{ $t('Confirmed') }}</dt>
                    <dd>
                        <time :datetime="props.registration.confirmedAt">
                            {{ confirmedLabel }}
                        </time>
                    </dd>
                </template>
            </dl>
        </section>

        <section
            v-if="props.grants.length > 0"
            class="flex flex-col gap-2"
            aria-labelledby="registration-grants"
        >
            <h2 id="registration-grants" class="text-lg font-medium">
                {{ $t('What this includes') }}
            </h2>
            <ul class="flex flex-col gap-1 text-sm">
                <li
                    v-for="grant in props.grants"
                    :key="`${grant.kind}-${grant.role}`"
                    class="flex items-baseline gap-2"
                >
                    <span class="font-medium">{{ grant.quantity }}×</span>
                    <span class="capitalize">{{ grant.role }}</span>
                    <span class="text-text-muted"
                        >({{ grantKindLabel(grant.kind) }})</span
                    >
                </li>
            </ul>
        </section>

        <section
            v-if="props.payAgainUrl"
            class="flex flex-col items-start gap-3"
            aria-labelledby="registration-pay-again"
        >
            <p id="registration-pay-again" class="text-sm">
                {{
                    $t(
                        'Your payment time ran out. Your registration stands — pay now to settle it.',
                    )
                }}
            </p>
            <Button @click="router.post(props.payAgainUrl)">
                {{ $t('Pay now') }}
            </Button>
        </section>

        <template v-for="slot in props.slots" :key="slot.component">
            <component
                :is="resolveRegisteredComponent(slot.component)"
                v-if="resolveRegisteredComponent(slot.component)"
                v-bind="slot.props"
            />
        </template>

        <section
            v-if="props.billing"
            class="flex flex-col gap-2"
            aria-labelledby="registration-billing"
        >
            <h2 id="registration-billing" class="text-lg font-medium">
                {{ $t('Billing details') }}
            </h2>
            <address class="text-sm break-words text-text-muted not-italic">
                <span class="block text-text">
                    {{ props.billing.recipientName }}
                </span>
                <span v-if="props.billing.addressLine" class="block">
                    {{ props.billing.addressLine }}
                </span>
                <span v-if="props.billing.city" class="block">
                    {{ props.billing.postalCode }} {{ props.billing.city }}
                    <template v-if="props.billing.countryCode">
                        ({{ props.billing.countryCode }})
                    </template>
                </span>
                <span v-if="props.billing.email" class="block break-all">
                    {{ props.billing.email }}
                </span>
                <span v-if="props.billing.vatId" class="block">
                    {{ $t('VAT ID :id', { id: props.billing.vatId }) }}
                </span>
            </address>
        </section>
    </div>
</template>
