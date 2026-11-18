<script setup lang="ts">
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Tag } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { labelBatch } from '@/routes/admin/events/attendees';
import { labelStations } from '@/routes/admin/events/entrance';

/**
 * The label batch of the attendee list (#801): the labels of everything the
 * list shows with its search and filters, or only the ones still missing, at
 * one of the event's label stations, in the list's order. The dialog names the
 * count (read from the server when it opens), says the station must be online
 * and that unprinted jobs expire after 30 minutes, and after queuing links to
 * the station page where progress and failures show.
 */
const props = defineProps<{
    eventId: string;
    /** The list's search and filters, as the print view takes them. */
    query: Record<string, string>;
}>();

// The attendee page's own props: its usable stations, and the count the
// dialog asked for (absent until then).
const page = usePage<{
    labelStations: Konventix.Admission.Data.LabelStationOptionData[];
    labelBatch?: Konventix.Admission.Data.LabelBatchPlanData | null;
}>();
const stations = computed(() => page.props.labelStations);
const plan = computed(() => page.props.labelBatch);

type Scope = 'listed' | 'pending';

const printable = computed(() =>
    stations.value.filter((station) => station.printsLabels),
);
const open = ref<Scope | null>(null);
const queued = ref(false);
const form = useForm<{ stationId: string | null }>({
    stationId: null,
});

function show(scope: Scope): void {
    queued.value = false;
    form.reset();
    form.clearErrors();
    form.stationId = printable.value[0]?.id ?? null;
    open.value = scope;
    // The count is read for the list as it is filtered now.
    router.reload({ only: ['labelBatch'] });
}

watch(stations, () => {
    if (!printable.value.some((s) => s.id === form.stationId)) {
        form.stationId = printable.value[0]?.id ?? null;
    }
});

const count = computed(() => {
    if (!plan.value) {
        return null;
    }

    return open.value === 'pending' ? plan.value.missing : plan.value.listed;
});
const limited = computed(() => {
    if (!plan.value) {
        return false;
    }

    return open.value === 'pending'
        ? plan.value.missingLimited
        : plan.value.listedLimited;
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const chosen = computed(() =>
    printable.value.find((station) => station.id === form.stationId),
);

function submit(): void {
    form.transform((data) => ({
        ...props.query,
        ...data,
        scope: open.value,
    })).post(labelBatch(props.eventId).url, {
        preserveScroll: true,
        onSuccess: () => (queued.value = true),
    });
}
</script>

<template>
    <template v-if="printable.length > 0">
        <Button
            variant="outline"
            size="sm"
            data-test="attendees-labels-pending"
            @click="show('pending')"
        >
            <Tag class="size-4" />
            {{ $t('Print missing labels') }}
        </Button>
        <Button
            variant="outline"
            size="sm"
            data-test="attendees-labels-listed"
            @click="show('listed')"
        >
            <Tag class="size-4" />
            {{ $t('Print labels for this list') }}
        </Button>

        <Dialog
            :open="open !== null"
            @update:open="(value) => (value ? null : (open = null))"
        >
            <DialogContent data-test="label-batch-dialog">
                <DialogHeader>
                    <DialogTitle>
                        {{
                            open === 'pending'
                                ? $t('Print missing labels')
                                : $t('Print labels for this list')
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            open === 'pending'
                                ? $t(
                                      'One label for each ticket of this list that has no printed label yet, in the order of the list.',
                                  )
                                : $t(
                                      'One label for each valid ticket of this list, in the order of the list, with what each holder has chosen to show.',
                                  )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <template v-if="!queued">
                    <p
                        class="text-sm font-medium"
                        data-test="label-batch-count"
                        role="status"
                    >
                        <template v-if="count === null">
                            {{ $t('Counting labels…') }}
                        </template>
                        <template v-else>
                            {{
                                $t('Labels to print: :count', {
                                    count: String(count),
                                })
                            }}
                        </template>
                    </p>
                    <p
                        v-if="limited && plan"
                        class="text-sm text-text-muted"
                        data-test="label-batch-limit"
                    >
                        {{
                            $t(
                                'The list is longer than one batch takes: only the first :limit are printed. Print again afterwards for the rest.',
                                { limit: String(plan.limit) },
                            )
                        }}
                    </p>

                    <div class="grid gap-2">
                        <Label for="label-batch-station">{{
                            $t('Label station')
                        }}</Label>
                        <Select v-model="form.stationId">
                            <SelectTrigger id="label-batch-station">
                                <SelectValue
                                    :placeholder="$t('Choose a label station')"
                                />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="station in printable"
                                    :key="station.id"
                                    :value="station.id"
                                >
                                    {{ station.label }}
                                    ({{
                                        station.online
                                            ? $t('online now')
                                            : $t('not seen recently')
                                    }})
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <p
                            v-if="errors.stationId || errors.scope"
                            class="text-sm text-danger"
                            role="alert"
                        >
                            {{ errors.stationId ?? errors.scope }}
                        </p>
                    </div>

                    <Alert>
                        <AlertDescription data-test="label-batch-notice">
                            {{
                                $t(
                                    'The station must be online to print. Jobs it has not printed within 30 minutes expire, and the labels have to be asked for again.',
                                )
                            }}
                        </AlertDescription>
                    </Alert>

                    <div class="flex items-center gap-3">
                        <Button
                            type="button"
                            variant="secondary"
                            @click="open = null"
                        >
                            {{ $t('Cancel') }}
                        </Button>
                        <Button
                            type="button"
                            data-test="label-batch-submit"
                            :disabled="
                                form.processing ||
                                chosen === undefined ||
                                count === null ||
                                count === 0
                            "
                            @click="submit"
                        >
                            {{
                                count === null
                                    ? $t('Print labels')
                                    : $t('Print :count labels', {
                                          count: String(count),
                                      })
                            }}
                        </Button>
                    </div>
                </template>

                <template v-else>
                    <Alert>
                        <AlertDescription data-test="label-batch-queued">
                            {{
                                $t(
                                    'The labels are queued. Progress and failures show on the label stations page.',
                                )
                            }}
                        </AlertDescription>
                    </Alert>
                    <div class="flex items-center gap-3">
                        <Button as-child data-test="label-batch-stations-link">
                            <Link :href="labelStations(eventId).url">
                                {{ $t('Label stations') }}
                            </Link>
                        </Button>
                        <Button
                            type="button"
                            variant="secondary"
                            @click="open = null"
                        >
                            {{ $t('Close') }}
                        </Button>
                    </div>
                </template>
            </DialogContent>
        </Dialog>
    </template>
</template>
