<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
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
import { index as attendeesIndex } from '@/routes/admin/events/attendees';
import { labelReprint } from '@/routes/admin/tickets';
import CheckInDialog from '../../../components/attendees/CheckInDialog.vue';
import CheckOutDialog from '../../../components/attendees/CheckOutDialog.vue';
import TicketBadges from '../../../components/attendees/TicketBadges.vue';
import TicketDoorChecks from '../../../components/attendees/TicketDoorChecks.vue';
import TicketFacts from '../../../components/attendees/TicketFacts.vue';
import TicketHistory from '../../../components/attendees/TicketHistory.vue';
import { admissionStateLabel } from '../../../lib/labels';

type Ticket = Konventix.Admission.Data.TicketDetailData;

/**
 * One ticket in the console (attendee-list design §4.4, D-ATT-05, #329):
 * reference, state, validity, holder and buyer (each linking to the user
 * page), type, the door checks with their answers, the full check-in
 * history, the registration as Admission knows it, the badge ledger,
 * and the same Check in / Check out actions as the attendee list.
 *
 * A ticket another module holds (ADR-0085: a competition entry, a pickup
 * order) shows a *Locked* badge beside its holder and what holds it, in
 * that module's own words. The console offers no holder change here, and
 * none would pass: the Actions refuse a locked ticket.
 */
const props = defineProps<{ ticket: Ticket }>();

const checkingIn = ref(false);
const checkingOut = ref(false);
const reprinting = ref(false);

// The label reprint (#655): one of the event's label stations.
const reprintForm = useForm<{ stationId: string | null }>({
    stationId: props.ticket.labelStations[0]?.id ?? null,
});

function reprint(): void {
    reprintForm.post(labelReprint(props.ticket.admissionId).url, {
        preserveScroll: true,
        onSuccess: () => {
            reprinting.value = false;
        },
    });
}
</script>

<template>
    <Head :title="$t('Ticket :reference', { reference: ticket.reference })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Ticket :reference', { reference: ticket.reference })"
            :description="`${ticket.eventName} · ${ticket.ticketType} · ${admissionStateLabel(ticket.state)}`"
        >
            <Button as-child variant="outline" size="sm">
                <Link :href="attendeesIndex(ticket.eventId).url">
                    <ArrowLeft class="size-4" />
                    {{ $t('Attendees') }}
                </Link>
            </Button>
            <Button
                v-if="ticket.badgeUrl !== null"
                as-child
                variant="outline"
                size="sm"
                data-test="print-a6"
            >
                <a :href="ticket.badgeUrl" target="_blank" rel="noopener">
                    {{ $t('Print A6 badge') }}
                </a>
            </Button>
            <Button
                v-if="ticket.canPrintBadge && ticket.labelStations.length > 0"
                variant="outline"
                size="sm"
                data-test="reprint-label"
                @click="reprinting = true"
            >
                {{ $t('Reprint label') }}
            </Button>
            <Button
                size="sm"
                :disabled="!ticket.canCheckIn"
                @click="checkingIn = true"
            >
                {{ $t('Check in') }}
            </Button>
            <Button
                size="sm"
                variant="secondary"
                :disabled="!ticket.canCheckOut"
                @click="checkingOut = true"
            >
                {{ $t('Check out') }}
            </Button>
        </AdminPageHeader>

        <Alert
            v-if="
                ticket.canPrintBadge &&
                (!ticket.labelAllowed || !ticket.a6Allowed)
            "
            data-test="badge-rules-notice"
        >
            <AlertDescription>
                <template v-if="!ticket.labelAllowed && !ticket.a6Allowed">
                    {{
                        $t(
                            'The badge rules give this ticket neither a label nor an A6 badge. You may still print them; the print is logged.',
                        )
                    }}
                </template>
                <template v-else-if="!ticket.labelAllowed">
                    {{
                        $t(
                            'The badge rules give this ticket no label. You may still print one; the print is logged.',
                        )
                    }}
                </template>
                <template v-else>
                    {{
                        $t(
                            'The badge rules give this ticket no A6 badge. You may still print one; the print is logged.',
                        )
                    }}
                </template>
            </AlertDescription>
        </Alert>

        <TicketFacts :ticket="ticket" />

        <TicketDoorChecks :checks="ticket.doorChecks" />

        <section class="flex flex-col gap-2">
            <h2 class="text-base font-semibold">
                {{ $t('Check-in history') }}
            </h2>
            <TicketHistory :history="ticket.history" />
        </section>

        <section class="flex flex-col gap-2" data-test="badge-ledger">
            <h2 class="text-base font-semibold">
                {{ $t('Badges and labels') }}
            </h2>
            <TicketBadges :issuances="ticket.issuances" />
        </section>
    </div>

    <Dialog v-model:open="reprinting">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('Reprint label') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'The label is printed at the chosen station with what the holder has chosen to show.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <div class="grid gap-2">
                <Label for="reprint-station">{{ $t('Label station') }}</Label>
                <Select v-model="reprintForm.stationId">
                    <SelectTrigger id="reprint-station">
                        <SelectValue
                            :placeholder="$t('Choose a label station')"
                        />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="station in ticket.labelStations"
                            :key="station.id"
                            :value="station.id"
                        >
                            {{ station.label }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>
            <div class="flex items-center gap-3">
                <Button
                    type="button"
                    variant="secondary"
                    @click="reprinting = false"
                >
                    {{ $t('Cancel') }}
                </Button>
                <Button
                    type="button"
                    :disabled="
                        reprintForm.processing || reprintForm.stationId === null
                    "
                    @click="reprint"
                >
                    {{ $t('Print label') }}
                </Button>
            </div>
        </DialogContent>
    </Dialog>

    <CheckInDialog v-model:open="checkingIn" :ticket="ticket" />
    <CheckOutDialog v-model:open="checkingOut" :ticket="ticket" />
</template>
