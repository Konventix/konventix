<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import {
    CheckCircle2,
    CircleAlert,
    Info,
    Minus,
    PackageCheck,
    Plus,
} from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, nextTick, ref, watch } from 'vue';
import PersonName from '@/components/PersonName.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { formatDateTime } from '@/lib/datetime';
import { handOver, prepare } from '@/routes/admin/events/pickups';
import { fulfillmentStatusLabel, pickupProgressLabel } from '../../lib/labels';
import {
    clampQuantity,
    handOverLines,
    nextQuantities,
    requiredAge,
    unitsChosen,
    unpackedLines,
} from '../../lib/pickupHandover';
import type { Quantities } from '../../lib/pickupHandover';
import AgeRestrictionBadge from '../AgeRestrictionBadge.vue';

/**
 * One pickup order at the counter (F5d, D-COM-23, D-COM-24, D-COM-33): what
 * was ordered and what is left, "prepared" per line or for all, and the
 * handover — a quantity per line, the rest stays, and the confirmation that
 * the person collecting is old enough where a line is marked 16 or 18.
 *
 * Every move is a request to the server, which owns the rules
 * (`MarkLinePrepared`, `HandOverLines`): this panel only never offers what
 * they would refuse. The ticket holder's name and check-in state are a hint
 * and say so — whoever shows the code collects.
 */
const props = defineProps<{
    eventId: string;
    order: Konventix.Commerce.Data.PickupOrderData;
}>();

const emit = defineEmits<{
    (e: 'next'): void;
}>();

/** True while a request of this panel is in flight; the page pauses its refresh meanwhile. */
const busy = defineModel<boolean>('busy', { default: false });

const quantities = ref<Quantities>(nextQuantities({}, props.order.lines));
const ageConfirmed = ref(false);
const error = ref<string | null>(null);

watch(
    () => props.order.lines,
    (lines) => {
        quantities.value = nextQuantities(quantities.value, lines);
    },
);

const age = computed(() => requiredAge(props.order.lines, quantities.value));
const chosen = computed(() => unitsChosen(quantities.value));
const unpacked = computed(() => unpackedLines(props.order.lines));

// A confirmation given for 18 does not stand once the 18 line is taken out.
watch(age, (now) => {
    if (now === null) {
        ageConfirmed.value = false;
    }
});

const checkInText = computed(() => {
    const holder = props.order.buyerName;

    if (props.order.ticketCheckedIn === null) {
        return trans('No ticket is tied to this order.');
    }

    return props.order.ticketCheckedIn
        ? trans(':name holds the ticket and is checked in.', {
              name: holder ?? trans('The ticket holder'),
          })
        : trans(':name holds the ticket and is not checked in yet.', {
              name: holder ?? trans('The ticket holder'),
          });
});

function setQuantity(lineId: string, value: unknown): void {
    const entry = quantities.value[lineId];

    if (entry === undefined) {
        return;
    }

    entry.quantity = clampQuantity(value, entry.left);
    error.value = null;
}

/**
 * A number typed past what is left (or below nothing) is held to the limit in
 * the state; the box shows the same, or it would keep saying 9 while 3 go out.
 * Left alone while it is empty or the same number, so editing stays natural.
 */
function correctInput(event: Event, lineId: string): void {
    const target = event.target as HTMLInputElement;

    void nextTick(() => {
        const held = quantities.value[lineId]?.quantity ?? 0;

        if (target.value !== '' && Number(target.value) !== held) {
            target.value = String(held);
        }
    });
}

function step(lineId: string, by: number): void {
    setQuantity(lineId, (quantities.value[lineId]?.quantity ?? 0) + by);
}

function send(
    url: string,
    data: Record<string, unknown>,
    onSuccess?: () => void,
): void {
    busy.value = true;
    error.value = null;

    router.post(url, data as never, {
        preserveScroll: true,
        preserveState: true,
        onSuccess,
        onError: (bag) => {
            error.value = bag.handover ?? Object.values(bag)[0] ?? null;
        },
        onFinish: () => {
            busy.value = false;
        },
    });
}

function markPrepared(lineIds: string[] | null): void {
    send(prepare({ event: props.eventId, order: props.order.orderId }).url, {
        orderLineIds: lineIds,
    });
}

function submit(): void {
    if (chosen.value === 0) {
        error.value = trans(
            'Choose at least one line and how many to hand over.',
        );

        return;
    }

    // The server refuses the same, with the same words; asking here saves the
    // round trip at a busy counter.
    if (age.value !== null && !ageConfirmed.value) {
        error.value = trans(
            'Confirm that the person collecting is at least :age years old.',
            { age: String(age.value) },
        );

        return;
    }

    send(
        handOver({ event: props.eventId, order: props.order.orderId }).url,
        {
            lines: handOverLines(quantities.value),
            ageConfirmed: ageConfirmed.value,
        },
        () => {
            ageConfirmed.value = false;
        },
    );
}

function lineSummary(line: Konventix.Commerce.Data.PickupLineData): string {
    const parts = [
        trans('Ordered: :count', { count: String(line.quantity) }),
        trans('Handed over: :count', {
            count: String(line.handedOverQuantity),
        }),
    ];

    if (line.creditedQuantity > 0) {
        parts.push(
            trans('Refunded: :count', { count: String(line.creditedQuantity) }),
        );
    }

    parts.push(trans('Left: :count', { count: String(line.leftQuantity) }));

    return parts.join(' · ');
}

const progressClass: Record<string, string> = {
    paid: 'bg-warning/15 text-warning-contrast',
    prepared: 'bg-accent/15 text-accent',
    partial: 'bg-warning/15 text-warning-contrast',
    done: 'bg-success/15 text-success',
};
</script>

<template>
    <section
        class="flex flex-col gap-5 rounded-lg border border-border bg-surface p-4 sm:p-6"
        :aria-labelledby="`pickup-${order.orderId}`"
        data-test="pickup-panel"
    >
        <header class="flex flex-wrap items-start justify-between gap-3">
            <div class="flex min-w-0 flex-col gap-1">
                <h2
                    :id="`pickup-${order.orderId}`"
                    class="text-xl font-semibold break-words text-text"
                >
                    <PersonName
                        :name="order.buyerName"
                        :username="order.buyerUsername"
                        :fallback="order.orderReference"
                    />
                </h2>
                <p class="text-sm break-words text-text-muted">
                    <span class="font-mono" data-test="panel-reference">{{
                        order.orderReference
                    }}</span>
                    <span v-if="order.paidAt">
                        ·
                        {{
                            $t('Paid :date', {
                                date: formatDateTime(order.paidAt),
                            })
                        }}
                    </span>
                </p>
            </div>
            <div class="flex flex-col items-end gap-1">
                <span
                    class="font-mono text-2xl font-semibold tracking-widest"
                    data-test="panel-code"
                    >{{ order.pickupCode }}</span
                >
                <Badge
                    variant="outline"
                    :class="progressClass[order.progress]"
                    data-test="panel-progress"
                >
                    {{ pickupProgressLabel(order.progress) }}
                </Badge>
            </div>
        </header>

        <p
            class="flex items-start gap-2 text-sm text-text-muted"
            data-test="ticket-hint"
        >
            <Info class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span>
                {{ checkInText }}
                {{
                    $t(
                        'This is a hint only: whoever shows the code collects the goods.',
                    )
                }}
            </span>
        </p>

        <p
            v-if="!order.open"
            role="status"
            class="flex items-center gap-2 text-success"
            data-test="panel-complete"
        >
            <CheckCircle2 class="size-5 shrink-0" aria-hidden="true" />
            <span>{{
                $t('Everything in this order has been handed over.')
            }}</span>
        </p>

        <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
            <ul
                class="flex flex-col divide-y divide-border"
                data-test="panel-lines"
            >
                <li
                    v-for="line in order.lines"
                    :key="line.orderLineId"
                    class="flex flex-col gap-3 py-3 first:pt-0 sm:flex-row sm:items-center sm:justify-between"
                    :data-test="`line-${line.orderLineId}`"
                >
                    <div class="flex min-w-0 flex-col gap-1">
                        <span
                            class="flex flex-wrap items-center gap-2 font-medium break-words"
                        >
                            {{ line.label }}
                            <AgeRestrictionBadge
                                v-if="line.minimumAge !== null"
                                :restriction="
                                    String(
                                        line.minimumAge,
                                    ) as Konventix.Commerce.Enums.AgeRestriction
                                "
                            />
                        </span>
                        <span class="text-sm text-text-muted">{{
                            lineSummary(line)
                        }}</span>
                        <span class="text-sm text-text-muted">{{
                            line.status === null
                                ? ''
                                : fulfillmentStatusLabel(line.status)
                        }}</span>
                    </div>

                    <div
                        v-if="line.leftQuantity > 0"
                        class="flex flex-wrap items-center gap-2"
                    >
                        <Button
                            v-if="line.status === 'paid'"
                            type="button"
                            variant="outline"
                            class="min-h-11"
                            :disabled="busy"
                            data-test="prepare-line"
                            @click="markPrepared([line.orderLineId])"
                        >
                            <PackageCheck aria-hidden="true" />
                            {{ $t('Prepared') }}
                            <span class="sr-only">{{ line.label }}</span>
                        </Button>

                        <div
                            class="flex items-center gap-1"
                            role="group"
                            :aria-label="
                                $t('Hand over now: :item', {
                                    item: line.label,
                                })
                            "
                        >
                            <Button
                                type="button"
                                variant="outline"
                                size="icon-lg"
                                class="size-11"
                                :disabled="
                                    busy ||
                                    (quantities[line.orderLineId]?.quantity ??
                                        0) === 0
                                "
                                :aria-label="$t('One less')"
                                data-test="less"
                                @click="step(line.orderLineId, -1)"
                            >
                                <Minus aria-hidden="true" />
                            </Button>
                            <Input
                                type="number"
                                inputmode="numeric"
                                min="0"
                                :max="line.leftQuantity"
                                class="h-11 w-20 text-center text-lg"
                                :model-value="
                                    quantities[line.orderLineId]?.quantity ?? 0
                                "
                                :aria-label="
                                    $t('Units to hand over: :item', {
                                        item: line.label,
                                    })
                                "
                                data-test="quantity"
                                @input="
                                    (event: Event) =>
                                        correctInput(event, line.orderLineId)
                                "
                                @update:model-value="
                                    (value) =>
                                        setQuantity(line.orderLineId, value)
                                "
                            />
                            <Button
                                type="button"
                                variant="outline"
                                size="icon-lg"
                                class="size-11"
                                :disabled="
                                    busy ||
                                    (quantities[line.orderLineId]?.quantity ??
                                        0) >= line.leftQuantity
                                "
                                :aria-label="$t('One more')"
                                data-test="more"
                                @click="step(line.orderLineId, 1)"
                            >
                                <Plus aria-hidden="true" />
                            </Button>
                        </div>
                    </div>
                </li>
            </ul>

            <template v-if="order.open">
                <label
                    v-if="age !== null"
                    class="flex min-h-11 items-start gap-3 rounded-lg border border-warning bg-warning/10 p-3 text-sm"
                    data-test="age-confirmation"
                >
                    <Checkbox
                        class="mt-0.5 size-6"
                        :model-value="ageConfirmed"
                        :aria-describedby="error ? 'pickup-error' : undefined"
                        @update:model-value="
                            (value: boolean | 'indeterminate') => {
                                ageConfirmed = value === true;
                                error = null;
                            }
                        "
                    />
                    <span>
                        <span class="block font-medium">{{
                            $t('Age check: :age years', { age: String(age) })
                        }}</span>
                        <span class="text-text-muted">{{
                            $t(
                                'I have checked the ID of the person collecting: they are at least :age years old.',
                                { age: String(age) },
                            )
                        }}</span>
                    </span>
                </label>

                <p
                    v-if="error"
                    id="pickup-error"
                    role="alert"
                    class="flex items-start gap-2 text-sm text-danger"
                    data-test="panel-error"
                >
                    <CircleAlert
                        class="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <span>{{ error }}</span>
                </p>

                <div class="flex flex-wrap items-center gap-3">
                    <Button
                        type="submit"
                        size="lg"
                        class="min-h-12 px-6"
                        :disabled="busy"
                        data-test="hand-over"
                    >
                        {{ $t('Hand over') }}
                        <span v-if="chosen > 0" class="tabular-nums"
                            >({{ chosen }})</span
                        >
                    </Button>
                    <Button
                        v-if="unpacked.length > 0"
                        type="button"
                        variant="outline"
                        size="lg"
                        class="min-h-12 px-6"
                        :disabled="busy"
                        data-test="prepare-all"
                        @click="markPrepared(null)"
                    >
                        <PackageCheck aria-hidden="true" />
                        {{ $t('Mark all prepared') }}
                    </Button>
                </div>
            </template>
        </form>

        <div v-if="!order.open" class="flex flex-wrap items-center gap-3">
            <Button
                type="button"
                size="lg"
                class="min-h-12 px-6"
                data-test="next-order"
                @click="emit('next')"
            >
                {{ $t('Next order') }}
            </Button>
        </div>
    </section>
</template>
