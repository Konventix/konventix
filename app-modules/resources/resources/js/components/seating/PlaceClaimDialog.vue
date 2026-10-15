<script setup lang="ts">
import { useForm, useHttp } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import {
    options as claimOptions,
    place as placeClaim,
} from '@/routes/admin/seating/claims';
import { assignmentsOf, chosenElsewhere } from '../../lib/placement';
import type { PlaceOption } from '../../lib/placement';
import PlaceCombobox from './PlaceCombobox.vue';

/**
 * The orga's placement of one claim (#279). One row per non-revoked ticket
 * when the registration has tickets, else one row per seat. A claim that is
 * already partly placed arrives with its current places pre-filled and the
 * dialog submits the full set, because the registration-level pick path
 * replaces every booking of the claim. The claim's own current places are
 * selectable in addition to the free ones. Reused by the reseat dialog.
 */
type Claim = {
    id: string;
    registrantName: string | null;
    quantity: number;
    admissions: { id: string; holderName: string | null }[];
};

type Current = { placeId: string; ref: string; admissionId: string | null };

const props = defineProps<{ claim: Claim | null }>();
const open = defineModel<boolean>('open', { default: false });

const http = useHttp<
    Record<string, never>,
    { places: PlaceOption[]; current: Current[] }
>({});
const places = ref<PlaceOption[]>([]);
const loading = ref(false);
const loadFailed = ref(false);

const rows = ref<
    {
        key: string;
        label: string;
        admissionId: string | null;
        placeId: string;
    }[]
>([]);
const form = useForm<{
    assignments: { admissionId: string | null; placeId: string }[];
}>({
    assignments: [],
});

// The refusal is keyed `placeIds`, which is no field of the form.
const placeIdsError = computed(
    () => (form.errors as Record<string, string | undefined>).placeIds,
);

const chosen = computed(() => rows.value.map((row) => row.placeId));

async function load(claim: Claim): Promise<void> {
    loading.value = true;
    loadFailed.value = false;
    form.clearErrors();

    try {
        const body = await http.get(claimOptions(claim.id).url);
        const current = body.current;

        // The claim's own seats are offered too, ahead of the free ones.
        const own: PlaceOption[] = current
            .filter((c) => !body.places.some((p) => p.id === c.placeId))
            .map((c) => ({
                id: c.placeId,
                ref: c.ref,
                label: c.ref,
                zone: null,
                category: '',
            }));
        places.value = [...own, ...body.places];

        rows.value =
            claim.admissions.length > 0
                ? claim.admissions.map((admission) => ({
                      key: admission.id,
                      label:
                          admission.holderName ??
                          trans('Ticket without holder'),
                      admissionId: admission.id,
                      placeId:
                          current.find((c) => c.admissionId === admission.id)
                              ?.placeId ?? '',
                  }))
                : Array.from({ length: claim.quantity }, (_, i) => ({
                      key: String(i),
                      label: trans('Seat :number', { number: String(i + 1) }),
                      admissionId: null,
                      placeId: current[i]?.placeId ?? '',
                  }));
    } catch {
        loadFailed.value = true;
    } finally {
        loading.value = false;
    }
}

watch(
    () => [open.value, props.claim?.id] as const,
    ([isOpen]) => {
        if (isOpen && props.claim) {
            void load(props.claim);
        }
    },
    { immediate: true },
);

function submit(): void {
    if (!props.claim) {
        return;
    }

    form.assignments = assignmentsOf(rows.value);
    form.post(placeClaim(props.claim.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-xl">
            <DialogHeader>
                <DialogTitle>{{ $t('Assign seats') }}</DialogTitle>
                <DialogDescription>
                    {{ props.claim?.registrantName ?? '' }}
                </DialogDescription>
            </DialogHeader>

            <Skeleton v-if="loading" class="h-24 w-full" />
            <p v-else-if="loadFailed" role="alert" class="text-sm text-danger">
                {{ $t('Could not load the free seats.') }}
            </p>

            <form
                v-else
                class="flex flex-col gap-4"
                novalidate
                @submit.prevent="submit"
            >
                <div
                    v-for="(row, index) in rows"
                    :key="row.key"
                    class="flex flex-col gap-1.5"
                >
                    <Label :for="`place-${row.key}`">{{ row.label }}</Label>
                    <PlaceCombobox
                        :id="`place-${row.key}`"
                        v-model="row.placeId"
                        :places="places"
                        :disabled-ids="chosenElsewhere(chosen, index)"
                        :invalid="!!placeIdsError"
                    />
                </div>
                <InputError :message="placeIdsError" />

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
                        :disabled="
                            form.processing || chosen.every((id) => id === '')
                        "
                    >
                        {{ $t('Assign seats') }}
                    </Button>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
