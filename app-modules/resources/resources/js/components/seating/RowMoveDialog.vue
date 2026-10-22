<script setup lang="ts">
import { useForm, useHttp } from '@inertiajs/vue3';
import { computed, ref, useId, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { focusFirstInvalid } from '@/composables/useFormField';
import { move, rowTargets } from '@/routes/admin/seating/claims';
import EventPlanEmbed from '../plan/EventPlanEmbed.vue';
import { rowTicketFigures } from './rowTickets';

/**
 * The organiser moves a row ticket to another row (ADR-0090 point 6, design
 * §7.3/§7.4, D-RES-12): the completely empty rows open to its categories and
 * large enough for its people, as one radio group — each row one choice with
 * its label, seats, plan and zone in words — and the organiser's plan below,
 * the rows on offer highlighted and the chosen one alone once there is a
 * choice. The radio group is the keyboard path; the plan adds nothing it
 * cannot do. A row outside the type's size range is said, not hidden: the
 * organiser may leave the range (I5). The server decides: the move locks and
 * re-checks the row, maps the picks by position and tells the holders it
 * unpicks.
 */
type Target = Konventix.Resources.Data.RowTargetData;

const props = defineProps<{
    eventId: string;
    claimId: string | null;
    title: string;
    people: number;
}>();
const open = defineModel<boolean>('open', { default: false });

const http = useHttp<Record<string, never>, { rows: Target[] }>({});
const rows = ref<Target[]>([]);
const loading = ref(false);
const loadFailed = ref(false);
const formRoot = ref<HTMLFormElement | null>(null);
const groupId = useId();
const form = useForm<{ seatRowId: string }>({ seatRowId: '' });

const highlighted = computed(() => {
    const chosen = rows.value.find((row) => row.id === form.seatRowId);

    return chosen ? chosen.placeIds : rows.value.flatMap((row) => row.placeIds);
});

async function load(claimId: string): Promise<void> {
    loading.value = true;
    loadFailed.value = false;
    form.reset();
    form.clearErrors();

    try {
        rows.value = (await http.get(rowTargets(claimId).url)).rows;
    } catch {
        loadFailed.value = true;
    } finally {
        loading.value = false;
    }
}

watch(
    () => [open.value, props.claimId] as const,
    ([isOpen, claimId]) => {
        if (isOpen && claimId) {
            void load(claimId);
        }
    },
    { immediate: true },
);

function where(row: Target): string {
    return [row.planName, row.zone].filter(Boolean).join(' · ');
}

function submit(): void {
    if (!props.claimId) {
        return;
    }

    form.post(move(props.claimId).url, {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
        onError: () => void focusFirstInvalid(formRoot.value ?? undefined),
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-3xl">
            <DialogHeader>
                <DialogTitle>{{ $t('Move the row ticket') }}</DialogTitle>
                <DialogDescription>
                    {{ props.title }} ·
                    {{
                        $tChoice(
                            '{1} :count person|[0,*] :count people',
                            props.people,
                            { count: String(props.people) },
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <Skeleton v-if="loading" class="h-24 w-full" />
            <p v-else-if="loadFailed" role="alert" class="text-sm text-danger">
                {{ $t('Could not load the free rows.') }}
            </p>

            <form
                v-else
                ref="formRoot"
                class="flex flex-col gap-4"
                novalidate
                @submit.prevent="submit"
            >
                <p
                    v-if="rows.length === 0"
                    role="status"
                    class="text-sm text-text-muted"
                >
                    {{
                        $t(
                            'No row is completely empty and large enough for this row ticket right now.',
                        )
                    }}
                </p>

                <fieldset v-else class="flex flex-col gap-2">
                    <legend class="mb-2 text-sm font-medium">
                        {{ $t('Empty rows that fit') }}
                    </legend>
                    <label
                        v-for="row in rows"
                        :key="row.id"
                        :for="`${groupId}-${row.id}`"
                        class="flex min-h-11 cursor-pointer flex-wrap items-center gap-x-3 gap-y-1 rounded-controls edge-controls border-border px-3 py-2 text-sm hover:bg-subtle has-[:checked]:border-accent has-[:checked]:bg-subtle"
                        data-test="row-target"
                    >
                        <input
                            :id="`${groupId}-${row.id}`"
                            v-model="form.seatRowId"
                            type="radio"
                            name="seatRowId"
                            :value="row.id"
                            class="size-4 accent-accent"
                            :aria-invalid="
                                form.errors.seatRowId ? 'true' : undefined
                            "
                            :aria-describedby="
                                form.errors.seatRowId
                                    ? `${groupId}-error`
                                    : undefined
                            "
                        />
                        <span class="font-medium text-text">{{
                            row.label
                        }}</span>
                        <span class="text-text-muted">{{
                            rowTicketFigures(props.people, row.seatCount)
                        }}</span>
                        <span v-if="where(row)" class="text-text-muted">{{
                            where(row)
                        }}</span>
                        <span v-if="row.groupsOnly" class="text-text-muted">{{
                            $t('Groups only')
                        }}</span>
                        <span
                            v-if="!row.fitsRange"
                            class="text-warning-contrast"
                            >{{ $t("Outside the ticket's row size") }}</span
                        >
                    </label>
                </fieldset>

                <InputError
                    :id="`${groupId}-error`"
                    :message="form.errors.seatRowId"
                />

                <EventPlanEmbed
                    v-if="open && rows.length > 0"
                    :event-id="props.eventId"
                    surface="row-move"
                    :highlighted-place-ids="highlighted"
                    :poll="false"
                    compact
                />

                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'The holders keep their seat by position in the row. Whoever has no seat at that position in the new row is told to choose again.',
                        )
                    }}
                </p>

                <div class="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="open = false"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="form.processing || form.seatRowId === ''"
                    >
                        {{ $t('Move row ticket') }}
                    </Button>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
