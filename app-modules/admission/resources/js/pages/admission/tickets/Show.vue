<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ArrowLeft, CalendarPlus, ClipboardList, FileDown } from '@lucide/vue';
import { computed } from 'vue';
import MyTicketsController from '@/actions/Konventix/Admission/Http/Controllers/MyTicketsController';
import TicketDownloadController from '@/actions/Konventix/Admission/Http/Controllers/TicketDownloadController';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { calendar } from '@/routes/event';
import { show as showRegistration } from '@/routes/registration/mine';
import TicketBadgeSettings from '../../../components/TicketBadgeSettings.vue';
import TicketCard from '../../../components/TicketCard.vue';
import TicketEventBand from '../../../components/TicketEventBand.vue';
import TicketHolderBand from '../../../components/TicketHolderBand.vue';
import TicketManagerRow from '../../../components/TicketManagerRow.vue';

/**
 * One ticket, on screen (#292 §4.5): the event band with the banner, the
 * holder band with the scan code, and the ways out — the PDF, the
 * calendar file, and the seat picker when Resources opens it to this
 * viewer. The page offers this one ticket and nothing more (#316): the PDF
 * download is the holder's route, so it shows for the holder only. The
 * registration's combined file lives on the registration page, for its
 * buyer — a manager who does not hold this ticket reaches it through the
 * "Registration" link below, never from here.
 *
 * The two file links are plain anchors, not Inertia `<Link>`s — they
 * stream a download, and an Inertia visit would expect a page back.
 *
 * A manager whose ticket nobody holds yet also gets the assign prompt (#650):
 * the same row the registration page shows, with the same endpoints, so
 * "This one is mine" and "Invite" are one click from "My tickets". `assign`
 * is null for a holder and for a held ticket; once the event is over the row
 * says so and offers nothing (ADR-0092).
 *
 * The manager also gets the way back to the registration the ticket came
 * from — `registration.mine.show` is the registrant's own page, so a
 * holder who did not buy it gets no link they could not open.
 */
const props = defineProps<{
    id: Konventix.Admission.Data.TicketPageData['id'];
    eventId: Konventix.Admission.Data.TicketPageData['eventId'];
    eventName: Konventix.Admission.Data.TicketPageData['eventName'];
    eventSlug: Konventix.Admission.Data.TicketPageData['eventSlug'];
    eventStartsAt: Konventix.Admission.Data.TicketPageData['eventStartsAt'];
    eventEndsAt: Konventix.Admission.Data.TicketPageData['eventEndsAt'];
    eventTimezone: Konventix.Admission.Data.TicketPageData['eventTimezone'];
    venueLabel: Konventix.Admission.Data.TicketPageData['venueLabel'];
    bannerUrl: Konventix.Admission.Data.TicketPageData['bannerUrl'];
    bannerAlt: Konventix.Admission.Data.TicketPageData['bannerAlt'];
    bannerSrcset?: Konventix.Admission.Data.TicketPageData['bannerSrcset'];
    badge?: Konventix.Admission.Data.TicketPageData['badge'];
    handout?: Konventix.Admission.Data.TicketPageData['handout'];
    serialLabel?: Konventix.Admission.Data.TicketPageData['serialLabel'];
    role: Konventix.Admission.Data.TicketPageData['role'];
    state: Konventix.Admission.Data.TicketPageData['state'];
    validRange: Konventix.Admission.Data.TicketPageData['validRange'];
    holderUsername: Konventix.Admission.Data.TicketPageData['holderUsername'];
    isHolder: Konventix.Admission.Data.TicketPageData['isHolder'];
    isManager: Konventix.Admission.Data.TicketPageData['isManager'];
    checkedIn: Konventix.Admission.Data.TicketPageData['checkedIn'];
    qrSvg: Konventix.Admission.Data.TicketPageData['qrSvg'];
    doorCode: Konventix.Admission.Data.TicketPageData['doorCode'];
    seat: Konventix.Admission.Data.TicketPageData['seat'];
    registrationId: Konventix.Admission.Data.TicketPageData['registrationId'];
    assign: Konventix.Admission.Data.TicketPageData['assign'];
    slots: {
        module: string;
        component: string;
        props: Record<string, unknown>;
    }[];
}>();

const assignRow = computed(() => props.assign?.admissions[0] ?? null);
const assignError = computed(
    () =>
        (usePage().props.errors as Record<string, string> | undefined)?.holder,
);
</script>

<template>
    <Head
        :title="
            props.eventName
                ? $t('Ticket · :event', { event: props.eventName })
                : $t('Ticket')
        "
    />

    <div class="mx-auto w-full max-w-2xl px-4 py-6">
        <Link
            :href="MyTicketsController.index.url()"
            class="mb-4 inline-flex items-center gap-1 text-sm text-text-muted hover:text-text"
        >
            <ArrowLeft class="size-4" aria-hidden="true" />
            {{ $t('My tickets') }}
        </Link>

        <TicketCard
            :holo="props.state !== 'revoked'"
            :event-mark="props.eventSlug"
            :aria-label="$t('Ticket')"
        >
            <TicketEventBand
                :event-name="props.eventName"
                :event-slug="props.eventSlug"
                :event-starts-at="props.eventStartsAt"
                :event-ends-at="props.eventEndsAt"
                :event-timezone="props.eventTimezone"
                :venue-label="props.venueLabel"
                :banner-url="props.bannerUrl"
                :banner-alt="props.bannerAlt"
                :banner-srcset="props.bannerSrcset"
            />

            <TicketHolderBand
                :qr-svg="props.qrSvg"
                :door-code="props.doorCode"
                :holder-username="props.holderUsername"
                :role="props.role"
                :valid-range="props.validRange"
                :seat-label="props.seat?.wording ?? null"
                :checked-in="props.checkedIn"
                :serial-label="props.serialLabel"
            />

            <TicketBadgeSettings
                v-if="props.badge"
                :admission-id="props.id"
                :badge="props.badge"
            />

            <section
                v-if="props.handout"
                class="grid gap-3 p-4"
                data-test="ticket-handout"
            >
                <p class="text-sm" data-test="ticket-handout-text">
                    <template
                        v-if="
                            props.handout.label &&
                            props.handout.a6 === 'printer'
                        "
                    >
                        {{
                            $t(
                                'At the entrance you get your A6 badge from the printer and a label.',
                            )
                        }}
                    </template>
                    <template
                        v-else-if="
                            props.handout.label && props.handout.a6 === 'batch'
                        "
                    >
                        {{
                            $t(
                                'At the entrance you get your A6 badge from the prepared stack and a label.',
                            )
                        }}
                    </template>
                    <template
                        v-else-if="
                            props.handout.label &&
                            props.handout.a6 === 'download'
                        "
                    >
                        {{
                            $t(
                                'Download your A6 badge, print it and bring it. At the entrance you get a label.',
                            )
                        }}
                    </template>
                    <template v-else-if="props.handout.label">
                        {{ $t('At the entrance you get a label.') }}
                    </template>
                    <template v-else-if="props.handout.a6 === 'printer'">
                        {{
                            $t(
                                'At the entrance you get your A6 badge from the printer.',
                            )
                        }}
                    </template>
                    <template v-else-if="props.handout.a6 === 'batch'">
                        {{
                            $t(
                                'At the entrance you get your A6 badge from the prepared stack.',
                            )
                        }}
                    </template>
                    <template v-else>
                        {{
                            $t('Download your A6 badge, print it and bring it.')
                        }}
                    </template>
                </p>
                <div v-if="props.handout.downloadUrl">
                    <a
                        :href="props.handout.downloadUrl"
                        class="inline-flex min-h-11 items-center gap-2 rounded-controls edge-controls-flat bg-accent px-4 py-2 text-sm font-medium text-on-accent shadow-controls-flat hover:bg-accent/90"
                        data-test="ticket-badge-download"
                    >
                        <FileDown class="size-4" aria-hidden="true" />
                        {{ $t('Download badge') }}
                    </a>
                </div>
            </section>

            <footer
                class="flex flex-wrap items-center gap-2 border-t border-border bg-surface p-4"
            >
                <a
                    v-if="props.isHolder"
                    :href="TicketDownloadController.holder.url(props.id)"
                    class="inline-flex min-h-11 items-center gap-2 rounded-controls edge-controls-flat bg-accent px-4 py-2 text-sm font-medium text-on-accent shadow-controls-flat hover:bg-accent/90"
                >
                    <FileDown class="size-4" aria-hidden="true" />
                    {{ $t('Download PDF') }}
                </a>
                <Link
                    v-if="props.isManager && props.registrationId"
                    :href="showRegistration(props.registrationId).url"
                    class="inline-flex min-h-11 items-center gap-2 rounded-controls edge-controls border-border px-4 py-2 text-sm font-medium text-text shadow-controls-flat hover:border-accent"
                >
                    <ClipboardList class="size-4" aria-hidden="true" />
                    {{ $t('Registration') }}
                </Link>
                <a
                    v-if="props.eventSlug"
                    :href="calendar(props.eventSlug).url"
                    class="inline-flex min-h-11 items-center gap-2 rounded-controls edge-controls border-border px-4 py-2 text-sm font-medium text-text shadow-controls-flat hover:border-accent"
                >
                    <CalendarPlus class="size-4" aria-hidden="true" />
                    {{ $t('Add to calendar') }}
                </a>
                <!-- Resources' seat button, when the viewer may pick (§6.4). -->
                <template v-for="slot in props.slots" :key="slot.component">
                    <component
                        :is="resolveRegisteredComponent(slot.component)"
                        v-bind="slot.props"
                    />
                </template>
            </footer>
        </TicketCard>

        <section
            v-if="props.assign && assignRow"
            id="assign"
            class="mt-6 flex flex-col gap-3"
            aria-labelledby="ticket-assign"
        >
            <h2 id="ticket-assign" class="text-lg font-medium">
                {{ $t('This ticket is not assigned to anyone yet') }}
            </h2>
            <p v-if="!props.assign.eventClosed" class="text-sm text-text-muted">
                {{
                    $t(
                        'Claim it for yourself or invite the person it is for. Each ticket admits one person.',
                    )
                }}
            </p>
            <ul class="flex flex-col gap-3">
                <TicketManagerRow
                    :admission="assignRow"
                    :manager-holds-one="props.assign.holdsOne"
                    :event-closed="props.assign.eventClosed"
                    :error="assignError"
                    hide-ticket-link
                />
            </ul>
        </section>
    </div>
</template>
