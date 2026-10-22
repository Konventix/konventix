<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import RowSwitchController from '@/actions/Konventix/Resources/Http/Controllers/RowSwitchController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { show as showEvent } from '@/routes/event';
import { show as showRegistration } from '@/routes/registration/mine';
import PlanRowOutlines from '../../components/plan/PlanRowOutlines.vue';
import PlanTabs from '../../components/plan/PlanTabs.vue';
import SeatPlanScene from '../../components/plan/SeatPlanScene.vue';
import { rowTicketFigures } from '../../components/seating/rowTickets';

/**
 * Change row (ADR-0090 point 6, design §7.4, D-RES-10): a row ticket's buyer
 * moves the ticket to another completely empty row of the type's size range,
 * after confirmation and until the event starts; the price stays. The page
 * is the picker in row mode: the rows on offer are one radio group — each row
 * a single choice with its label, its seats in words, its plan and zone —
 * which is the keyboard and screen reader path, and the plan beside it shows
 * the rows outlined and the chosen one selected; a tap on a place of an
 * offered row chooses that row. The holders keep their seat by position;
 * whoever has none in the new row is told to choose again (the server's
 * `MoveRowClaim` decides and re-checks everything under the row's lock).
 */
// Mirrors `RowSwitchData` (a bare alias fails the SFC macro resolver, see Pick.vue).
type Props = {
    registrationId: string;
    claim: Konventix.Resources.Data.SeatClaimData;
    currentRow: Konventix.Resources.Data.RowTargetData | null;
    people: number;
    groupName: string | null;
    mayChange: boolean;
    refusal: string | null;
    targets: Konventix.Resources.Data.RowTargetData[];
    plans: Konventix.Resources.Data.PlanViewData[];
    categories: Konventix.Resources.Data.CategoryData[];
};
type PlaceState = Konventix.Resources.Enums.PlaceState;

const props = defineProps<Props>();

const field = useFormField('seatRowId');
const selected = ref('');

const rowOfPlace = computed(() => {
    const map = new Map<string, string>();

    for (const target of props.targets) {
        for (const placeId of target.placeIds) {
            map.set(placeId, target.id);
        }
    }

    return map;
});

const chosen = computed(
    () => props.targets.find((target) => target.id === selected.value) ?? null,
);

const activePlanId = ref(
    props.currentRow?.planId ??
        props.targets[0]?.planId ??
        props.plans[0]?.id ??
        '',
);
const activePlan = computed(
    () => props.plans.find((plan) => plan.id === activePlanId.value) ?? null,
);

watch(chosen, (target) => {
    if (target !== null) {
        activePlanId.value = target.planId;
    }
});

/** The scene's reading: the offered rows free, the ticket's own row mine, the rest not for this choice. */
const availability = computed<Record<string, PlaceState>>(() => {
    const states: Record<string, PlaceState> = {};

    for (const plan of props.plans) {
        for (const element of plan.document.elements) {
            if (element.kind === 'place') {
                states[element.id] = 'unavailable';
            }
        }
    }

    for (const placeId of props.currentRow?.placeIds ?? []) {
        states[placeId] = 'mine';
    }

    for (const placeId of rowOfPlace.value.keys()) {
        states[placeId] = 'free';
    }

    return states;
});

/** Only the rows that matter here are outlined: the ticket's own and the ones on offer. */
const outlinedDocument = computed(() => {
    if (activePlan.value === null) {
        return null;
    }

    const shown = new Set([
        ...props.targets.map((target) => target.id),
        ...(props.currentRow ? [props.currentRow.id] : []),
    ]);

    return {
        ...activePlan.value.document,
        seatRows: activePlan.value.document.seatRows.filter((row) =>
            shown.has(row.id),
        ),
    };
});

function onPlace(placeId: string): void {
    const rowId = rowOfPlace.value.get(placeId);

    if (rowId !== undefined) {
        selected.value = rowId;
    }
}

function where(target: Konventix.Resources.Data.RowTargetData): string {
    return [target.planName, target.zone].filter(Boolean).join(' · ');
}

const pageTitle = computed(() => trans('Change row'));
</script>

<template>
    <Head :title="pageTitle" />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-6 px-4 py-6">
        <div>
            <Link
                :href="showRegistration(props.registrationId)"
                class="mb-4 inline-flex items-center gap-2 text-sm text-text-muted hover:text-text"
            >
                <ArrowLeft class="size-4" />
                {{ $t('Your registration') }}
            </Link>

            <header class="space-y-1">
                <h1 class="text-xl font-semibold tracking-tight">
                    {{ pageTitle
                    }}<template v-if="props.claim.eventName">
                        —
                        <Link
                            v-if="props.claim.eventSlug"
                            :href="showEvent(props.claim.eventSlug).url"
                            class="underline-offset-4 hover:underline"
                        >
                            {{ props.claim.eventName }}
                        </Link>
                        <template v-else>{{ props.claim.eventName }}</template>
                    </template>
                </h1>
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'Your row ticket can move to another completely empty row that fits it. The price stays the same.',
                        )
                    }}
                </p>
            </header>
        </div>

        <section
            class="flex flex-col gap-1 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
            aria-labelledby="current-row-heading"
        >
            <h2 id="current-row-heading" class="text-sm font-medium">
                {{ $t('Your row') }}
            </h2>
            <p class="text-base text-text">
                {{ props.currentRow?.label ?? $t('No row yet') }}
                <span v-if="props.groupName" class="text-text-muted">
                    · {{ props.groupName }}</span
                >
            </p>
            <p v-if="props.currentRow" class="text-sm text-text-muted">
                {{ rowTicketFigures(props.people, props.currentRow.seatCount)
                }}<template v-if="where(props.currentRow)">
                    · {{ where(props.currentRow) }}</template
                >
            </p>
        </section>

        <p
            v-if="!props.mayChange"
            role="status"
            class="rounded-surfaces-inset edge-surfaces border-border bg-surface-raised p-4 text-sm text-text-muted shadow-surfaces-flat"
        >
            {{ props.refusal }}
        </p>

        <template v-else>
            <p
                v-if="props.targets.length === 0"
                role="status"
                class="text-sm text-text-muted"
            >
                {{
                    $t(
                        'No other row that fits your ticket is completely empty right now.',
                    )
                }}
            </p>

            <Form
                v-else
                v-bind="RowSwitchController.store.form(props.registrationId)"
                #default="{ errors, processing }"
                :options="{ preserveScroll: true }"
                novalidate
                class="flex flex-col gap-6"
                @error="focusFirstInvalid()"
            >
                <fieldset class="flex flex-col gap-2">
                    <legend class="mb-2 text-lg font-medium">
                        {{ $t('Empty rows that fit') }}
                    </legend>
                    <label
                        v-for="target in props.targets"
                        :key="target.id"
                        :for="`${field.id}-${target.id}`"
                        class="flex min-h-11 cursor-pointer flex-wrap items-center gap-x-3 gap-y-1 rounded-controls edge-controls border-border px-3 py-2 text-sm hover:bg-subtle has-[:checked]:border-accent has-[:checked]:bg-subtle"
                        data-test="row-option"
                    >
                        <input
                            :id="`${field.id}-${target.id}`"
                            v-model="selected"
                            type="radio"
                            name="seatRowId"
                            :value="target.id"
                            class="size-4 accent-accent"
                            v-bind="field.memberAttrs(errors.seatRowId)"
                        />
                        <span class="font-medium text-text">{{
                            target.label
                        }}</span>
                        <span class="text-text-muted">{{
                            rowTicketFigures(props.people, target.seatCount)
                        }}</span>
                        <span v-if="where(target)" class="text-text-muted">{{
                            where(target)
                        }}</span>
                    </label>
                </fieldset>

                <InputError :id="field.errorId" :message="errors.seatRowId" />

                <PlanTabs
                    v-if="props.plans.length > 1"
                    v-model="activePlanId"
                    :plans="props.plans"
                />

                <div
                    v-if="activePlan"
                    :id="`plan-panel-${activePlan.id}`"
                    :role="props.plans.length > 1 ? 'tabpanel' : undefined"
                    :aria-labelledby="
                        props.plans.length > 1
                            ? `plan-tab-${activePlan.id}`
                            : undefined
                    "
                >
                    <SeatPlanScene
                        :plan="activePlan"
                        :categories="props.categories"
                        :availability="availability"
                        :selected-ids="chosen?.placeIds ?? []"
                        :description="
                            $t(
                                'The seat plan with the rows on offer outlined. Choose a row in the list above, or tap a seat of an outlined row.',
                            )
                        "
                        show-unavailable
                        @place="onPlace"
                    >
                        <template #overlay="{ pxPerUnit, zoom }">
                            <PlanRowOutlines
                                v-if="outlinedDocument"
                                :document="outlinedDocument"
                                :row-states="{}"
                                :selected-row-id="selected || null"
                                :px-per-unit="pxPerUnit"
                                :zoom="zoom"
                            />
                        </template>
                    </SeatPlanScene>
                </div>

                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'Everyone in your group keeps the seat at the same position in the new row. Whoever has no seat at that position is told to choose again.',
                        )
                    }}
                </p>

                <div class="flex flex-wrap items-center gap-3">
                    <Button type="submit" :disabled="processing || !chosen">
                        {{
                            processing ? $t('Saving…') : $t('Move to this row')
                        }}
                    </Button>
                    <span v-if="chosen" class="text-sm text-text-muted">{{
                        chosen.label
                    }}</span>
                </div>
            </Form>
        </template>
    </div>
</template>
