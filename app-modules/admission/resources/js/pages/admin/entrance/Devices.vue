<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, Copy, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import {
    formatDateTime,
    toInstant,
    toLocalDateTimeInput,
} from '@/lib/datetime';
import { revoke, store } from '@/routes/admin/events/entrance/devices';
import EntranceTabs from '../../../components/entrance/EntranceTabs.vue';

type Tabs = Konventix.Admission.Data.EntranceTabsData;
type Row = Konventix.Admission.Data.EntranceDeviceRowData;
type Option = Konventix.Admission.Data.CheckpointOptionData;
type Issued = Konventix.Admission.Data.IssuedDevicePairingData;

/**
 * Einlass → Devices (entrance PWA design §4.2, D-ENT-01). The list of the
 * event's door devices, "Add device", the pairing QR shown once, and Revoke.
 *
 * The pairing token reaches this page once, in `issued`; closing the dialog
 * reloads that prop away, so the token is gone from the page too. No
 * unsaved-changes guard on the add form: it lives in a dialog and creates a
 * credential, it is not an edit form.
 */
const props = defineProps<{
    tabs: Tabs;
    devices: Row[];
    checkpoints: Option[];
    defaultExpiresAt: string;
    issued: Issued | null;
}>();

const adding = ref(false);
const revoking = ref<Row | null>(null);
const pairingOpen = ref(props.issued !== null);
const copied = ref(false);

const labelField = useFormField('label', { scope: 'device' });

const form = useForm<{
    label: string;
    checkpointId: string | null;
    expiresAt: string;
}>({
    label: '',
    checkpointId: props.checkpoints[0]?.id ?? null,
    expiresAt: toLocalDateTimeInput(props.defaultExpiresAt),
});

const revokeForm = useForm({});

watch(
    () => props.issued,
    (issued) => {
        pairingOpen.value = issued !== null;
        copied.value = false;
    },
);

const hasDoors = computed(() => props.checkpoints.length > 0);

function openAdd(): void {
    form.reset();
    form.clearErrors();
    form.checkpointId = props.checkpoints[0]?.id ?? null;
    form.expiresAt = toLocalDateTimeInput(props.defaultExpiresAt);
    adding.value = true;
}

function submit(): void {
    form.transform((data) => ({
        ...data,
        expiresAt: toInstant(data.expiresAt),
    })).post(store(props.tabs.eventId).url, {
        preserveScroll: true,
        onSuccess: () => {
            adding.value = false;
        },
        onError: () => void focusFirstInvalid(),
    });
}

function confirmRevoke(): void {
    if (revoking.value === null) {
        return;
    }

    revokeForm.post(
        revoke({ event: props.tabs.eventId, device: revoking.value.id }).url,
        {
            preserveScroll: true,
            onSuccess: () => {
                revoking.value = null;
            },
        },
    );
}

/** Closing the dialog drops the token from the page as well as from the screen. */
function closePairing(): void {
    pairingOpen.value = false;
    router.reload({ only: ['issued'] });
}

async function copyLink(text: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = true;
    } catch {
        copied.value = false;
    }
}

function statusClass(status: Row['status']): string {
    return status === 'active'
        ? 'text-success'
        : status === 'revoked'
          ? 'text-danger'
          : 'text-text-muted';
}

function statusLabel(status: Row['status']): string {
    return status === 'active'
        ? trans('Active')
        : status === 'revoked'
          ? trans('Revoked')
          : trans('Expired');
}
</script>

<template>
    <Head :title="$t('Devices · :event', { event: tabs.eventName })" />

    <EntranceTabs :tabs="tabs">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'The scanners and tablets that check people in at the door',
                    )
                }}
            </p>
            <Button size="sm" @click="openAdd">
                <Plus class="size-4" />
                {{ $t('Add device') }}
            </Button>
        </div>

        <p
            v-if="devices.length === 0"
            class="rounded-lg border border-border bg-subtle px-3 py-2 text-sm text-text-muted"
            data-test="devices-empty"
        >
            {{ $t('No devices yet. Add one to let a tablet check people in.') }}
        </p>

        <div v-else class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-left text-sm" data-test="devices-table">
                <thead class="bg-subtle text-text-muted">
                    <tr>
                        <th scope="col" class="px-3 py-2">{{ $t('Label') }}</th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Checkpoint') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Status') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Last seen') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Valid until') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Created by') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Created') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            <span class="sr-only">{{ $t('Actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="row in devices"
                        :key="row.id"
                        class="border-t border-border"
                    >
                        <th scope="row" class="px-3 py-2 font-medium">
                            {{ row.label }}
                        </th>
                        <td class="px-3 py-2">
                            {{ row.checkpointName ?? '—' }}
                        </td>
                        <td class="px-3 py-2" :class="statusClass(row.status)">
                            {{ statusLabel(row.status) }}
                        </td>
                        <td class="px-3 py-2">
                            {{
                                row.lastSeenAt === null
                                    ? $t('Never')
                                    : formatDateTime(row.lastSeenAt)
                            }}
                        </td>
                        <td class="px-3 py-2">
                            {{
                                row.expiresAt === null
                                    ? '—'
                                    : formatDateTime(row.expiresAt)
                            }}
                        </td>
                        <td class="px-3 py-2">
                            {{ row.createdByName ?? '—' }}
                        </td>
                        <td class="px-3 py-2">
                            {{ formatDateTime(row.createdAt) }}
                        </td>
                        <td class="px-3 py-2 text-right">
                            <Button
                                v-if="row.status !== 'revoked'"
                                variant="outline"
                                size="sm"
                                @click="revoking = row"
                            >
                                {{ $t('Revoke') }}
                                <span class="sr-only">{{ row.label }}</span>
                            </Button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Add device -->
        <Dialog v-model:open="adding">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{ $t('Add device') }}</DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                'After saving you get a pairing code to scan with the tablet. It is shown only once.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>
                <form
                    class="flex flex-col gap-4"
                    novalidate
                    @submit.prevent="submit"
                >
                    <div class="grid gap-2">
                        <Label :for="labelField.id">{{ $t('Label') }}</Label>
                        <Input
                            v-bind="labelField.inputAttrs(form.errors.label)"
                            v-model="form.label"
                            maxlength="60"
                            autocomplete="off"
                            required
                        />
                        <InputError
                            :id="labelField.errorId"
                            :message="form.errors.label"
                        />
                    </div>

                    <div v-if="hasDoors" class="grid gap-2">
                        <Label for="device-checkpoint">{{
                            $t('Checkpoint')
                        }}</Label>
                        <Select v-model="form.checkpointId">
                            <SelectTrigger id="device-checkpoint">
                                <SelectValue
                                    :placeholder="$t('Choose a checkpoint')"
                                />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="option in checkpoints"
                                    :key="option.id"
                                    :value="option.id"
                                >
                                    {{ option.name }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError :message="form.errors.checkpointId" />
                    </div>
                    <p v-else class="text-sm text-text-muted">
                        {{
                            $t(
                                'This event has no door checkpoint yet, so “Haupteingang” is created with the device.',
                            )
                        }}
                    </p>

                    <DateTimeField
                        id="device-expires-at"
                        v-model="form.expiresAt"
                        :label="$t('Valid until')"
                        :hint="
                            $t(
                                'After this moment the device is locked out and has to be paired again.',
                            )
                        "
                        :error="form.errors.expiresAt"
                        required
                    />

                    <div class="flex items-center gap-3">
                        <Button
                            type="button"
                            variant="secondary"
                            :disabled="form.processing"
                            @click="adding = false"
                        >
                            {{ $t('Cancel') }}
                        </Button>
                        <Button type="submit" :disabled="form.processing">
                            {{ $t('Create device') }}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>

        <!-- The pairing QR, shown once -->
        <Dialog
            :open="pairingOpen"
            @update:open="(open: boolean) => !open && closePairing()"
        >
            <DialogContent v-if="issued">
                <DialogHeader>
                    <DialogTitle>
                        {{ $t('Pair :device', { device: issued.label }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                'Scan this code with the tablet’s camera app. It is shown only once: closing this window loses it for good.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <!-- Server-rendered SVG from bacon/bacon-qr-code, not user input. -->
                <div
                    v-if="issued.qrSvg"
                    class="mx-auto w-64 max-w-full rounded-lg bg-surface p-2 [&>svg]:size-full"
                    role="img"
                    :aria-label="
                        $t('Pairing code for :device', { device: issued.label })
                    "
                    data-test="pairing-qr"
                    v-html="issued.qrSvg"
                />
                <p
                    v-else
                    class="text-sm text-text-muted"
                    data-test="pairing-no-host"
                >
                    {{
                        $t(
                            'This brand has no domain yet, so there is no pairing link. Paste the device code into the door app instead.',
                        )
                    }}
                </p>

                <div class="grid gap-2">
                    <Label for="pairing-token">{{ $t('Device code') }}</Label>
                    <Input
                        id="pairing-token"
                        :model-value="issued.token"
                        readonly
                        class="font-mono text-xs"
                        @focus="($event.target as HTMLInputElement).select()"
                    />
                </div>

                <div class="flex items-center gap-3">
                    <Button
                        v-if="issued.pairUrl"
                        type="button"
                        variant="secondary"
                        @click="copyLink(issued.pairUrl)"
                    >
                        <component :is="copied ? Check : Copy" class="size-4" />
                        {{ copied ? $t('Copied') : $t('Copy link') }}
                    </Button>
                    <Button type="button" @click="closePairing">
                        {{ $t('Done') }}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>

        <!-- Revoke -->
        <Dialog
            :open="revoking !== null"
            @update:open="(open: boolean) => !open && (revoking = null)"
        >
            <DialogContent v-if="revoking">
                <DialogHeader>
                    <DialogTitle>
                        {{ $t('Revoke :device', { device: revoking.label }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                ':device stops working with its next request and wipes itself. Scans it has not synced yet are lost.',
                                { device: revoking.label },
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>
                <div class="flex items-center gap-3">
                    <Button
                        type="button"
                        variant="secondary"
                        :disabled="revokeForm.processing"
                        @click="revoking = null"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button
                        type="button"
                        variant="destructive"
                        :disabled="revokeForm.processing"
                        @click="confirmRevoke"
                    >
                        {{ $t('Revoke') }}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    </EntranceTabs>
</template>
