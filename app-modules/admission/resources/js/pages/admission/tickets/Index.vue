<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import TicketPageController from '@/actions/Konventix/Admission/Http/Controllers/TicketPageController';
import Heading from '@/components/Heading.vue';
import { show as showEvent } from '@/routes/event';

/**
 * "What can I get into" — the holder's own tickets, reached from the
 * account menu (design §7), and beneath them the tickets this person
 * bought for others (#292 §4.5): a manager who holds none of their group's
 * tickets still has an entry point. Every row offers the ticket page; the
 * PDF lives there, not here, since the page is where the scan code, the
 * seat and the calendar file are too. The event name is its own link to
 * the event's page when the summary knows the slug, so a row carries two
 * links side by side rather than one nested in the other; a holder is a
 * handle (ADR-0065). A managed ticket nobody holds, of an event still
 * open, carries an *Assign* action to its page (#650); once the event is
 * over (ADR-0092) it shows its status only.
 */
type Ticket = Konventix.Admission.Data.MyTicketData;

const props = defineProps<{
    tickets: Ticket[];
    managed: Ticket[];
}>();
</script>

<template>
    <Head :title="$t('My tickets')" />

    <div class="mx-auto w-full max-w-3xl px-4 py-6">
        <Heading
            as="h1"
            :title="$t('My tickets')"
            :description="$t('Every admission claimed under your account')"
        />

        <p v-if="props.tickets.length === 0" class="text-sm text-text-muted">
            {{ $t('No ticket has been claimed to your account yet.') }}
        </p>

        <ul v-else class="flex flex-col gap-3">
            <li
                v-for="ticket in props.tickets"
                :key="ticket.id"
                class="flex items-center gap-4 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
            >
                <span class="flex min-w-0 flex-1 flex-col gap-1">
                    <Link
                        v-if="ticket.eventSlug"
                        :href="showEvent(ticket.eventSlug).url"
                        class="font-medium break-words text-text hover:text-accent"
                    >
                        {{ ticket.eventName }}
                    </Link>
                    <span v-else class="font-medium break-words text-text">
                        {{ ticket.eventName }}
                    </span>
                    <span class="flex flex-wrap items-center gap-2 pt-1">
                        <span
                            class="rounded-controls-pill edge-controls-flat bg-subtle px-2 py-0.5 text-xs font-medium text-text capitalize shadow-controls-flat"
                        >
                            {{ ticket.role }}
                        </span>
                        <span
                            v-if="ticket.serialLabel"
                            class="text-xs text-text-muted"
                        >
                            {{ ticket.serialLabel }}
                        </span>
                    </span>
                </span>

                <Link
                    :href="
                        TicketPageController.show.url({ admission: ticket.id })
                    "
                    class="inline-flex min-h-9 shrink-0 items-center gap-1 rounded-controls edge-controls border-border px-3 text-sm font-medium text-text shadow-controls-flat hover:border-accent"
                >
                    {{ $t('Ticket') }}
                    <ChevronRight
                        class="size-4 shrink-0 text-text-muted"
                        aria-hidden="true"
                    />
                </Link>
            </li>
        </ul>

        <section
            v-if="props.managed.length > 0"
            class="mt-10 flex flex-col gap-3"
            aria-labelledby="managed-tickets"
        >
            <h2 id="managed-tickets" class="text-lg font-medium">
                {{ $t('Tickets you manage') }}
            </h2>
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'Bought by you, held by somebody else or nobody yet. Assign them from here or from the registration they belong to.',
                    )
                }}
            </p>
            <ul class="flex flex-col gap-3">
                <li
                    v-for="ticket in props.managed"
                    :key="ticket.id"
                    class="flex items-center gap-4 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
                >
                    <span class="flex min-w-0 flex-1 flex-col gap-1">
                        <Link
                            v-if="ticket.eventSlug"
                            :href="showEvent(ticket.eventSlug).url"
                            class="font-medium break-words text-text hover:text-accent"
                        >
                            {{ ticket.eventName }}
                        </Link>
                        <span v-else class="font-medium break-words text-text">
                            {{ ticket.eventName }}
                        </span>
                        <span class="text-sm text-text-muted">
                            {{
                                ticket.holderUsername
                                    ? `@${ticket.holderUsername}`
                                    : $t('Not yet assigned')
                            }}
                            ·
                            <span class="capitalize">{{ ticket.role }}</span>
                            <template v-if="ticket.serialLabel">
                                · {{ ticket.serialLabel }}
                            </template>
                        </span>
                    </span>

                    <Link
                        :href="
                            TicketPageController.show.url({
                                admission: ticket.id,
                            })
                        "
                        class="inline-flex min-h-9 shrink-0 items-center gap-1 rounded-controls edge-controls border-border px-3 text-sm font-medium text-text shadow-controls-flat hover:border-accent"
                    >
                        {{ $t('Ticket') }}
                        <ChevronRight
                            class="size-4 shrink-0 text-text-muted"
                            aria-hidden="true"
                        />
                    </Link>
                    <Link
                        v-if="ticket.assignable"
                        :href="`${TicketPageController.show.url({ admission: ticket.id })}#assign`"
                        class="inline-flex min-h-9 shrink-0 items-center rounded-controls edge-controls-flat bg-accent px-3 text-sm font-medium text-on-accent shadow-controls-flat hover:bg-accent/90"
                    >
                        {{ $t('Assign') }}
                    </Link>
                </li>
            </ul>
        </section>
    </div>
</template>
