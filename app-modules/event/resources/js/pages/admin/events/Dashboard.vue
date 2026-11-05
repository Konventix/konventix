<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    CalendarClock,
    Banknote,
    DoorOpen,
    Handshake,
    LayoutGrid,
    Menu,
    MessagesSquare,
    Pencil,
    RefreshCw,
    Users,
    UsersRound,
} from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { formatEventRange } from '@/lib/datetime';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { edit as editAgenda } from '@/routes/admin/events/agenda';
import { index as attendeesIndex } from '@/routes/admin/events/attendees';
import { index as entranceIndex } from '@/routes/admin/events/entrance';
import { edit as editHubLayout } from '@/routes/admin/events/hub';
import { index as posIndex } from '@/routes/admin/events/pos';
import { show as showShoutbox } from '@/routes/admin/events/shoutbox';
import { edit as editEventSponsors } from '@/routes/admin/events/sponsors';
import { index as staffingIndex } from '@/routes/admin/events/staffing';
import EventTransitionDialog from '../../../components/EventTransitionDialog.vue';
import { deskLinks } from '../../../lib/deskNavigation';
import { eventStateLabel, eventTransitionLabel } from '../../../lib/labels';

/**
 * Composes Event's own header with contributions from other modules'
 * `SlotRegistry` entries for the `event.admin.dashboard` slot (ADR-0003
 * enforcement point 3, docs/decisions/0003 "slots are an activation gate
 * point"). Contributions resolve through the registered-component
 * convention (`<module>/<path>` — see lib/moduleComponents.ts), so this
 * page never imports a module's card by guessing a path; it only resolves
 * the string contract each module's ServiceProvider declares in its own
 * `registerSlots()`.
 *
 * "Manual refresh" (LanCore's `Dashboard.vue` pattern) bumps `refreshToken`,
 * which each card watches to re-fetch its own endpoint — there is no shared
 * Inertia prop to reload, since each card owns its own client-side fetch.
 */
type SlotContribution = {
    module: string;
    component: string;
    props: Record<string, unknown>;
};

type EventHeader = {
    id: string;
    name: string;
    state: string;
    startsAt: string;
    endsAt: string;
    timezone: string;
};

const props = defineProps<{
    event: EventHeader;
    transitions: string[];
    /**
     * Which gateable modules this event's brand has switched on, for the
     * links *out* of this page. A card rendered inside it comes through
     * `slots` and is gated server-side; a link cannot, because
     * `SlotRegistry` gates on the ambient brand and the operator admin host
     * resolves none (ADR-0029). The controller asks `isActiveForBrand()`
     * instead and sends the answer here (ADR-0003, enforcement point 3).
     */
    modules: Record<string, boolean>;
    /**
     * Links out of this page that a capability opens: shown only to an
     * account that holds it, so the button never leads to a 403.
     */
    can: {
        attendees: boolean;
        entrance: boolean;
        pos: boolean;
        sponsors: boolean;
    };
    slots: SlotContribution[];
}>();

/**
 * The server sends exactly the transitions legal from the current state;
 * each maps to one lifecycle endpoint (one Action each — the guards live
 * there). Nothing is posted from the button itself (#672): it opens
 * `EventTransitionDialog`, and only that dialog's confirmation sends the one
 * request. Cancel's reason code is asked there too.
 */
const pending = ref<string | null>(null);
let posting = false;

function runTransition(
    transition: string,
    payload: Record<string, string>,
): void {
    if (posting) {
        return;
    }

    posting = true;
    pending.value = null;

    router.post(`/admin/events/${props.event.id}/${transition}`, payload, {
        preserveScroll: true,
        onFinish: () => {
            posting = false;
        },
    });
}

function confirmTransition(payload: { reason_code?: string }): void {
    if (pending.value !== null) {
        runTransition(pending.value, payload as Record<string, string>);
    }
}

const links = computed(() =>
    deskLinks({
        eventId: props.event.id,
        modules: props.modules,
        can: props.can,
        routes: {
            edit: (id) => ({ url: `/admin/events/${id}/edit` }),
            hub: editHubLayout,
            agenda: editAgenda,
            staffing: staffingIndex,
            sponsors: editEventSponsors,
            shoutbox: showShoutbox,
            attendees: attendeesIndex,
            entrance: entranceIndex,
            pos: posIndex,
        },
        labels: {
            edit: trans('Edit'),
            hub: trans('Live hub'),
            agenda: trans('Programme'),
            staffing: trans('Staffing'),
            sponsors: trans('Sponsors'),
            shoutbox: trans('Shoutbox'),
            attendees: trans('Attendees'),
            entrance: trans('Entrance'),
            pos: trans('Cash desk'),
        },
        icons: {
            edit: Pencil,
            hub: LayoutGrid,
            agenda: CalendarClock,
            staffing: UsersRound,
            sponsors: Handshake,
            shoutbox: MessagesSquare,
            attendees: Users,
            entrance: Banknote,
            DoorOpen,
            pos: Banknote,
        },
    }),
);

const stateBadgeClass: Record<string, string> = {
    draft: 'bg-surface-muted text-text-muted',
    announced: 'bg-accent/15 text-accent',
    published: 'bg-success/15 text-success',
    running: 'bg-success/15 text-success',
    concluded: 'bg-surface-muted text-text-muted',
    archived: 'bg-surface-muted text-text-muted',
    cancelled: 'bg-danger/15 text-danger',
};

const refreshToken = ref(0);
const refreshing = ref(false);

function refresh(): void {
    refreshing.value = true;
    refreshToken.value += 1;

    // Cards resolve their own fetch promise; this button only needs to show
    // "something happened" briefly rather than track every card's request.
    window.setTimeout(() => {
        refreshing.value = false;
    }, 400);
}
</script>

<template>
    <Head :title="event.name" />

    <div class="flex flex-col gap-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="flex min-w-0 flex-col gap-1">
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-2xl font-semibold break-words text-text">
                        {{ event.name }}
                    </h1>
                    <span
                        class="rounded px-1.5 py-0.5 text-xs"
                        :class="
                            stateBadgeClass[event.state] ??
                            'bg-surface-muted text-text-muted'
                        "
                    >
                        {{ eventStateLabel(event.state) }}
                    </span>
                </div>
                <p class="text-sm text-text-muted">
                    {{
                        formatEventRange(
                            event.startsAt,
                            event.endsAt,
                            event.timezone,
                        )
                    }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <Button
                    v-for="transition in props.transitions"
                    :key="transition"
                    :variant="
                        transition === 'cancel' ? 'destructive' : 'secondary'
                    "
                    size="sm"
                    @click="pending = transition"
                >
                    {{ eventTransitionLabel(transition) }}
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="refreshing"
                    @click="refresh"
                >
                    <RefreshCw
                        class="size-4"
                        :class="{ 'animate-spin': refreshing }"
                    />
                    {{ $t('Refresh') }}
                </Button>
                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <Button
                            variant="outline"
                            size="sm"
                            class="md:hidden"
                            :aria-label="$t('Event areas')"
                        >
                            <Menu class="size-4" />
                            {{ $t('Areas') }}
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuItem
                            v-for="link in links"
                            :key="link.key"
                            as-child
                        >
                            <Link :href="link.href">
                                <component :is="link.icon" class="size-4" />
                                {{ link.label }}
                            </Link>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </div>

        <!-- Areas out of this page: Agenda, Staffing, Sponsoring and
             Community only when the brand has the module on (ADR-0003, the
             controller sends `modules`), Admission's pages by capability.
             The rules live in lib/deskNavigation.ts. -->
        <nav
            :aria-label="$t('Event areas')"
            class="hidden flex-wrap gap-2 md:flex"
        >
            <Button
                v-for="link in links"
                :key="link.key"
                as-child
                variant="secondary"
                size="sm"
            >
                <Link :href="link.href">
                    <component :is="link.icon" class="size-4" />
                    {{ link.label }}
                </Link>
            </Button>
        </nav>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <template
                v-for="slot in slots"
                :key="`${slot.module}-${slot.component}`"
            >
                <component
                    :is="resolveRegisteredComponent(slot.component)"
                    v-if="resolveRegisteredComponent(slot.component)"
                    :event-id="event.id"
                    :refresh-token="refreshToken"
                    v-bind="slot.props"
                />
            </template>
        </div>

        <EventTransitionDialog
            :transition="pending"
            :event="event"
            @cancel="pending = null"
            @confirm="confirmTransition"
        />
    </div>
</template>
