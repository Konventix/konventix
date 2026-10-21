<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Camera } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import EntranceCheckInController from '@/actions/Konventix/Admission/Http/Controllers/Admin/EntranceCheckInController';
import { DataTable } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { DataTableFilters } from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import type { Scanner } from '@/entrance/lib/camera';
import type * as CameraNs from '@/entrance/lib/camera';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import CheckInDialog from '../../../components/attendees/CheckInDialog.vue';
import CheckOutDialog from '../../../components/attendees/CheckOutDialog.vue';
import {
    attendeeColumns,
    attendeeListRows,
} from '../../../components/attendees/columns';
import type {
    AttendeeListRow,
    AttendeeRow,
} from '../../../components/attendees/columns';
import EntranceTabs from '../../../components/entrance/EntranceTabs.vue';
import { resolveScan } from '../../../components/entrance/resolveScan';

/**
 * Einlass → Check-in (#328, spec §4.1, D-ENT-08): the desk fallback for a
 * door device that is down. A code from a USB/Bluetooth scanner (a keyboard
 * wedge: the text arrives and Enter submits) or from the laptop camera is
 * verified by the server for this event; the ticket is then found in the
 * attendee list's own search and the ordinary check-in dialog opens. A guest
 * without a readable code is found by name in the same box.
 *
 * Online only, on the console checkpoint, with the signed-in person as actor —
 * `CheckInFromConsole` does the write. There is no undo here: check-out
 * corrects, as in the attendee list.
 *
 * The camera decoder is imported on demand, never at load: the console does
 * not pay for it, and server rendering never touches `navigator`. The stream
 * stops when the camera dialog closes, a code is found, a check-in dialog
 * opens, the page is hidden or the tab is left.
 *
 * Other modules' panels (`slots`, the `admission.entrance.check-in` UI slot,
 * ADR-0003) stand next to the guest the desk has selected — the ticket a scan
 * resolved to, the one a row's check-in or check-out opened, or the row's
 * "Show seat on the plan" — and are told which one (`subject-ids`,
 * `subject-names`). Resources' seat locator draws the guest's seat on the plan
 * (D-RES-04); Admission knows nothing of what a panel shows and renders
 * nothing for a slot nobody fills. The selection outlives the dialog: the desk
 * is still telling the guest where to go after the check-in is done.
 */
type Paginated = {
    data: AttendeeRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
};

const props = defineProps<{
    tabs: Konventix.Admission.Data.EntranceTabsData;
    event: { id: string; name: string };
    attendees: Paginated;
    filters: DataTableFilters;
    outsideEventDay: boolean;
    openAdmissionId: string | null;
    /** Other modules' panels for the desk (`admission.entrance.check-in`). */
    slots: {
        module: string;
        component: string;
        props: Record<string, unknown>;
    }[];
}>();

type CameraModule = typeof CameraNs;

const SCAN_FIELD = 'entrance-scan-field';

const pageUrl = (): string =>
    EntranceCheckInController.show(props.event.id).url;

const { filters, setSearch, setPage } = useDataTable(pageUrl, {
    ...props.filters,
});

// The row menu's own check-in / check-out, next to the dialogs a scan opens.
const menuCheckIn = ref<AttendeeListRow | null>(null);
const menuCheckOut = ref<AttendeeListRow | null>(null);

// The guest the desk has selected, for the panels in the slot.
const selectedGuest = ref<{ admissionId: string; name: string } | null>(null);

function selectGuest(row: AttendeeListRow): void {
    selectedGuest.value = { admissionId: row.admissionId, name: row.name };
}

const columns = attendeeColumns({
    sortable: false,
    onCheckIn: (row) => {
        selectGuest(row);
        menuCheckIn.value = row;
    },
    onCheckOut: (row) => {
        selectGuest(row);
        menuCheckOut.value = row;
    },
    onShowSeat: selectGuest,
});
const rows = computed(() => attendeeListRows(props.attendees.data));

const scanValue = ref('');
const notice = ref<string | null>(null);
const resolving = ref(false);

function focusScanField(): void {
    void nextTick(() => document.getElementById(SCAN_FIELD)?.focus());
}

async function handleCode(raw: string): Promise<void> {
    const code = raw.trim();

    scanValue.value = '';

    if (code === '' || resolving.value) {
        return;
    }

    resolving.value = true;
    notice.value = null;

    const outcome = await resolveScan(
        EntranceCheckInController.resolve(props.event.id).url,
        code,
    );

    resolving.value = false;

    if (outcome.kind === 'admission') {
        filters.search = outcome.reference;
        router.get(
            pageUrl(),
            { search: outcome.reference, open: outcome.admissionId },
            { preserveScroll: true, replace: true },
        );
    } else if (outcome.kind === 'search') {
        setSearch(outcome.query);
    } else if (outcome.kind === 'refused') {
        notice.value = outcome.message;
    } else if (outcome.kind === 'oversized') {
        notice.value = trans('This code is too long to be a ticket code.');
    } else {
        notice.value = trans(
            'The code could not be checked. Check your connection and try again.',
        );
    }

    focusScanField();
}

/**
 * The ticket a scan resolved to, once the page has its row. The server
 * echoes any ULID as `openAdmissionId`; a row on this page is what makes it
 * a ticket of this event.
 */
const openRow = computed<AttendeeRow | null>(
    () =>
        props.attendees.data.find(
            (row) => row.admissionId === props.openAdmissionId,
        ) ?? null,
);

const checkInOpen = ref(false);
const checkOutOpen = ref(false);

// One dialog per resolved ticket: the page reloads after the write with a
// new row (now "in"), which must not open the check-out dialog behind it.
let handledAdmissionId: string | null = null;

watch(
    () => openRow.value?.admissionId ?? null,
    (admissionId) => {
        const row = openRow.value;

        if (admissionId === null || row === null) {
            handledAdmissionId = null;

            return;
        }

        if (admissionId === handledAdmissionId) {
            return;
        }

        handledAdmissionId = admissionId;
        selectGuest(attendeeListRows([row])[0]);

        if (row.canCheckIn) {
            checkInOpen.value = true;
        } else if (row.canCheckOut) {
            checkOutOpen.value = true;
        } else {
            notice.value = trans(
                'Ticket :reference can neither be checked in nor out right now.',
                { reference: row.reference },
            );
        }
    },
    { immediate: true },
);

// Back to a plain list, and to the scan field, once a dialog is done.
watch([checkInOpen, checkOutOpen], ([checkingIn, checkingOut]) => {
    if (checkingIn || checkingOut) {
        cameraOpen.value = false;

        return;
    }

    if (props.openAdmissionId !== null) {
        router.get(
            pageUrl(),
            { search: filters.search },
            { preserveScroll: true, preserveState: true, replace: true },
        );
    }

    focusScanField();
});

const cameraOpen = ref(false);
const cameraError = ref<string | null>(null);
const video = ref<HTMLVideoElement | null>(null);
let scanner: Scanner | null = null;

let startToken = 0;
let disposed = false;

async function startCamera(): Promise<void> {
    const token = ++startToken;
    const unavailable = trans(
        'The camera is not available. Use a scanner, or type the ticket reference.',
    );

    for (let attempt = 0; attempt < 5 && video.value === null; attempt++) {
        await nextTick();
    }

    if (video.value === null) {
        cameraError.value = unavailable;

        return;
    }

    let camera: CameraModule;

    try {
        camera = await import('@/entrance/lib/camera');
    } catch {
        cameraError.value = unavailable;

        return;
    }

    try {
        const started = await camera.startScanner(video.value, (code) => {
            cameraOpen.value = false;
            void handleCode(code);
        });

        // Closed, reopened or left while the decoder and the permission
        // prompt were pending: this stream belongs to nobody.
        if (token !== startToken || disposed || !cameraOpen.value) {
            started.stop();

            return;
        }

        scanner = started;
    } catch (error) {
        if (token !== startToken || disposed) {
            return;
        }

        cameraError.value =
            camera.cameraFailure(error) === 'denied'
                ? trans(
                      'Camera access was denied. Allow it in the browser, use a scanner, or type the ticket reference.',
                  )
                : unavailable;
    }
}

function stopCamera(): void {
    scanner?.stop();
    scanner = null;
}

watch(cameraOpen, (open) => {
    if (open) {
        cameraError.value = null;
        void startCamera();
    } else {
        stopCamera();
        focusScanField();
    }
});

function closeCameraWhenHidden(): void {
    if (document.hidden) {
        cameraOpen.value = false;
    }
}

onMounted(() => {
    document.addEventListener('visibilitychange', closeCameraWhenHidden);
    focusScanField();
});

onBeforeUnmount(() => {
    disposed = true;
    document.removeEventListener('visibilitychange', closeCameraWhenHidden);
    stopCamera();
});

const emptyMessage = computed(() =>
    props.filters.search
        ? trans('No ticket matches this search.')
        : trans(
              'Scan a ticket, or search by name, username, email or ticket reference.',
          ),
);

const pagination = computed(() => ({
    currentPage: props.attendees.current_page,
    lastPage: props.attendees.last_page,
    total: props.attendees.total,
    from: props.attendees.from,
    to: props.attendees.to,
}));
</script>

<template>
    <Head :title="$t('Check-in · :event', { event: event.name })" />

    <EntranceTabs :tabs="tabs">
        <div class="flex flex-col gap-6">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'For a door device that is down or a code that will not scan. Scan the ticket here, or search for the guest.',
                    )
                }}
            </p>

            <p
                v-if="outsideEventDay"
                role="status"
                class="rounded-lg border border-border bg-subtle px-3 py-2 text-sm text-text-muted"
                data-test="check-in-outside-event-day"
            >
                {{
                    $t(
                        'No event day covers today, so nobody can be checked in or out until the next event day.',
                    )
                }}
            </p>

            <form
                class="flex flex-wrap items-end gap-3"
                data-test="scan-form"
                @submit.prevent="handleCode(scanValue)"
            >
                <div class="grid min-w-0 grow basis-64 gap-2">
                    <Label :for="SCAN_FIELD">{{ $t('Scan a ticket') }}</Label>
                    <Input
                        :id="SCAN_FIELD"
                        v-model="scanValue"
                        autofocus
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                        :placeholder="
                            $t('Scan the QR code, or type a ticket reference')
                        "
                    />
                </div>
                <Button type="submit" :disabled="resolving">
                    {{ $t('Look up') }}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    data-test="open-camera"
                    @click="cameraOpen = true"
                >
                    <Camera class="size-4" />
                    {{ $t('Camera') }}
                </Button>
            </form>

            <p
                v-if="notice !== null"
                role="alert"
                class="text-sm text-danger"
                data-test="scan-notice"
            >
                {{ notice }}
            </p>

            <template
                v-for="slot in slots"
                :key="`${slot.module}-${slot.component}`"
            >
                <component
                    :is="resolveRegisteredComponent(slot.component)"
                    v-if="resolveRegisteredComponent(slot.component)"
                    v-bind="slot.props"
                    :subject-ids="
                        selectedGuest === null
                            ? []
                            : [selectedGuest.admissionId]
                    "
                    :subject-names="
                        selectedGuest === null
                            ? {}
                            : {
                                  [selectedGuest.admissionId]:
                                      selectedGuest.name,
                              }
                    "
                    :heading="$t('Seat of the guest')"
                />
            </template>

            <DataTableToolbar
                :search="filters.search ?? ''"
                :per-page="10"
                :per-page-options="[10]"
                :search-placeholder="
                    $t('Search by name, username, email or ticket reference…')
                "
                @update:search="setSearch"
            />

            <DataTable
                data-test="check-in-table"
                :columns="columns"
                :data="rows"
                :get-row-id="(row: AttendeeListRow) => row.admissionId"
                :pagination="pagination"
                :items-label="$t('tickets')"
                :empty="{ message: emptyMessage }"
                @update:page="setPage"
            />
        </div>

        <CheckInDialog
            v-if="openRow !== null"
            v-model:open="checkInOpen"
            :ticket="openRow"
        />
        <CheckOutDialog
            v-if="openRow !== null"
            v-model:open="checkOutOpen"
            :ticket="openRow"
        />

        <CheckInDialog
            v-if="menuCheckIn !== null"
            :open="true"
            :ticket="menuCheckIn"
            @update:open="menuCheckIn = null"
        />
        <CheckOutDialog
            v-if="menuCheckOut !== null"
            :open="true"
            :ticket="menuCheckOut"
            @update:open="menuCheckOut = null"
        />

        <Dialog v-model:open="cameraOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{ $t('Scan with the camera') }}</DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                'Hold the ticket QR code in front of the camera.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>
                <video
                    ref="video"
                    class="aspect-video w-full rounded-md bg-surface-inverted"
                    playsinline
                    muted
                    autoplay
                />
                <p
                    v-if="cameraError !== null"
                    role="alert"
                    class="text-sm text-danger"
                >
                    {{ cameraError }}
                </p>
            </DialogContent>
        </Dialog>
    </EntranceTabs>
</template>
