<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import {
    Armchair,
    CalendarX,
    Check,
    Copy,
    Lock,
    Ticket as TicketIcon,
    X,
} from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import HolderController from '@/actions/Konventix/Admission/Http/Controllers/HolderController';
import InviteController from '@/actions/Konventix/Admission/Http/Controllers/InviteController';
import TicketPageController from '@/actions/Konventix/Admission/Http/Controllers/TicketPageController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/datetime';
import InviteForm from './InviteForm.vue';

/**
 * One admission in the buyer's ticket manager (#292 §4.5): who holds it,
 * its seat, and the actions its state allows. The rules, in the order the
 * template asks them:
 *
 * - unassigned, no live invite → *This one is mine*, *Invite*;
 * - unassigned, live invite → *Copy link* (or the address it went to),
 *   *Withdraw*;
 * - assigned, not checked in → *Take back*;
 * - checked in → nothing to change, and the row says so;
 * - locked by another module (ADR-0085: a competition entry, a pickup
 *   order) → a *Locked* badge, what holds it in that module's own words,
 *   and every holder change disabled and described by that line. The
 *   server refuses them anyway (`AdmissionLockedException`); the row only
 *   says so before anybody tries. Withdrawing an invitation stays;
 * - the event is over (D-ADM-10, ADR-0092: concluded, archived or cancelled)
 *   → an *Event is over* badge and its sentence, no *This one is mine*, no
 *   *Invite*, no *Take back* and no invite link to copy. The server refuses
 *   them anyway (`EventClosedException`). The seat is shown, never offered
 *   for change from here; withdrawing a standing invitation stays, harmless.
 *
 * *Ticket* is offered on every row: the manager may open any ticket of
 * their registration. "This one is mine" is a primary action only while
 * the manager holds none of this registration's tickets; once they do, a
 * second one for themselves is still allowed but no longer suggested.
 *
 * `navigator.clipboard` is unavailable over plain HTTP and in older
 * browsers, so the link stays in a readable, selectable input and copying
 * is only the convenience on top of it (`StripeAccountCard.vue`'s stance).
 *
 * The holder is a handle (ADR-0065): `@username`, or "Assigned" for a
 * person the projection has no handle for yet — never the display name.
 */
type Row = Konventix.Admission.Data.ManagedAdmissionData;

const props = defineProps<{
    admission: Row;
    managerHoldsOne: boolean;
    eventClosed: boolean;
    error?: string;
    /** False on the ticket page itself, where a link back to the same ticket would be noise (#650). */
    hideTicketLink?: boolean;
}>();

const inviting = ref(false);

const locked = computed(() => props.admission.locks.length > 0);
const lockNoteId = computed(() => `ticket-lock-${props.admission.id}`);
const closedNoteId = computed(() => `ticket-closed-${props.admission.id}`);
const copied = ref(false);
const busy = ref(false);

/**
 * Where the invitation went and how long it stands. `expiresAt` arrives as
 * an ISO 8601 instant and is shown in the reader's own zone.
 */
const inviteNote = computed(() => {
    const invite = props.admission.invite;

    if (!invite) {
        return '';
    }

    return invite.intendedEmail
        ? trans('Invitation sent to :email, valid until :date.', {
              email: invite.intendedEmail,
              date: formatDateTime(invite.expiresAt),
          })
        : trans('Invite link created, valid until :date.', {
              date: formatDateTime(invite.expiresAt),
          });
});

const holderLabel = computed(() => {
    if (props.admission.isSelf) {
        return trans('You');
    }

    if (props.admission.holderUsername) {
        return `@${props.admission.holderUsername}`;
    }

    return props.admission.holderUserId
        ? trans('Assigned')
        : trans('Not yet assigned');
});

function run(request: () => void): void {
    if (busy.value) {
        return;
    }

    busy.value = true;
    request();
}

const visitOptions = {
    preserveScroll: true,
    onFinish: () => {
        busy.value = false;
    },
};

function claimForMyself(): void {
    run(() =>
        router.post(
            HolderController.store.url({ admission: props.admission.id }),
            {},
            visitOptions,
        ),
    );
}

function takeBack(): void {
    run(() =>
        router.delete(
            HolderController.destroy.url({ admission: props.admission.id }),
            visitOptions,
        ),
    );
}

function withdrawInvite(): void {
    run(() =>
        router.delete(
            InviteController.destroy.url({ admission: props.admission.id }),
            visitOptions,
        ),
    );
}

async function copyInviteLink(): Promise<void> {
    if (!props.admission.invite) {
        return;
    }

    try {
        await navigator.clipboard.writeText(props.admission.invite.url);
        copied.value = true;
        setTimeout(() => {
            copied.value = false;
        }, 2000);
    } catch {
        copied.value = false;
    }
}
</script>

<template>
    <li
        class="flex flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
    >
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                <span class="flex flex-wrap items-center gap-2">
                    <span class="font-medium text-text">{{ holderLabel }}</span>
                    <span
                        class="rounded-controls-pill edge-controls-flat bg-subtle px-2 py-0.5 text-xs font-medium text-text capitalize shadow-controls-flat"
                    >
                        {{ props.admission.role }}
                    </span>
                    <span
                        v-if="props.admission.checkedIn"
                        class="rounded-controls-pill edge-controls-flat bg-success/15 px-2 py-0.5 text-xs font-medium text-success shadow-controls-flat"
                    >
                        {{ $t('Checked in') }}
                    </span>
                    <span
                        v-if="locked"
                        class="inline-flex items-center gap-1 rounded-controls-pill edge-controls-flat bg-warning/15 px-2 py-0.5 text-xs font-medium text-warning shadow-controls-flat"
                    >
                        <Lock class="size-3" aria-hidden="true" />
                        {{ $t('Ticket locked') }}
                    </span>
                    <span
                        v-if="props.eventClosed"
                        class="inline-flex items-center gap-1 rounded-controls-pill edge-controls-flat bg-subtle px-2 py-0.5 text-xs font-medium text-text shadow-controls-flat"
                    >
                        <CalendarX class="size-3" aria-hidden="true" />
                        {{ $t('Event is over') }}
                    </span>
                </span>
                <span
                    v-if="locked"
                    :id="lockNoteId"
                    class="flex flex-col text-sm text-text-muted"
                >
                    <span
                        v-for="lock in props.admission.locks"
                        :key="`${lock.originModule}:${lock.reason}:${lock.label}`"
                    >
                        {{ $t('Locked by :label', { label: lock.label }) }}
                    </span>
                    <span>{{
                        $t('Its holder cannot change while it is locked.')
                    }}</span>
                </span>
                <span
                    v-if="props.eventClosed"
                    :id="closedNoteId"
                    class="text-sm text-text-muted"
                >
                    {{
                        $t(
                            'This event is over, so its tickets can no longer change hands.',
                        )
                    }}
                </span>
                <span
                    v-if="props.admission.seat"
                    class="flex items-center gap-1 text-sm text-text-muted"
                >
                    <Armchair class="size-4" aria-hidden="true" />
                    {{
                        $t('Seat :seat', {
                            seat: props.admission.seat.wording,
                        })
                    }}
                </span>
                <span
                    v-else-if="props.admission.invite && !props.eventClosed"
                    class="text-sm text-text-muted"
                >
                    {{ inviteNote }}
                </span>
            </span>

            <span class="flex flex-wrap items-center gap-2">
                <Link
                    v-if="!props.hideTicketLink"
                    :href="
                        TicketPageController.show.url({
                            admission: props.admission.id,
                        })
                    "
                    class="inline-flex min-h-9 items-center gap-1 rounded-controls edge-controls border-border px-3 text-sm font-medium text-text shadow-controls-flat hover:border-accent"
                >
                    <TicketIcon class="size-4" aria-hidden="true" />
                    {{ $t('Ticket') }}
                </Link>

                <Button
                    v-if="
                        props.eventClosed &&
                        !props.admission.holderUserId &&
                        props.admission.invite
                    "
                    type="button"
                    size="sm"
                    variant="ghost"
                    :disabled="busy"
                    :aria-describedby="closedNoteId"
                    @click="withdrawInvite"
                >
                    <X class="size-4" aria-hidden="true" />
                    {{ $t('Withdraw') }}
                </Button>

                <template
                    v-else-if="
                        !props.eventClosed &&
                        !props.admission.holderUserId &&
                        !props.admission.invite
                    "
                >
                    <Button
                        type="button"
                        size="sm"
                        :variant="props.managerHoldsOne ? 'outline' : 'default'"
                        :disabled="busy || locked"
                        :aria-describedby="locked ? lockNoteId : undefined"
                        @click="claimForMyself"
                    >
                        {{ $t('This one is mine') }}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        :disabled="locked"
                        :aria-describedby="locked ? lockNoteId : undefined"
                        :aria-expanded="inviting"
                        @click="inviting = !inviting"
                    >
                        {{ $t('Invite') }}
                    </Button>
                </template>

                <template
                    v-else-if="
                        !props.eventClosed &&
                        !props.admission.holderUserId &&
                        props.admission.invite
                    "
                >
                    <Button
                        v-if="!props.admission.invite.intendedEmail"
                        type="button"
                        size="sm"
                        variant="outline"
                        @click="copyInviteLink"
                    >
                        <Check
                            v-if="copied"
                            class="size-4"
                            aria-hidden="true"
                        />
                        <Copy v-else class="size-4" aria-hidden="true" />
                        {{ copied ? $t('Copied') : $t('Copy link') }}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        :disabled="busy"
                        @click="withdrawInvite"
                    >
                        <X class="size-4" aria-hidden="true" />
                        {{ $t('Withdraw') }}
                    </Button>
                </template>

                <Button
                    v-else-if="!props.eventClosed && !props.admission.checkedIn"
                    type="button"
                    size="sm"
                    variant="ghost"
                    :disabled="busy || locked"
                    :aria-describedby="locked ? lockNoteId : undefined"
                    @click="takeBack"
                >
                    {{ $t('Take back') }}
                </Button>
            </span>
        </div>

        <!-- The bearer link, readable and selectable whether or not the
             clipboard is available. -->
        <label
            v-if="
                !props.eventClosed &&
                props.admission.invite &&
                !props.admission.invite.intendedEmail &&
                !props.admission.holderUserId
            "
            class="flex flex-col gap-1 text-xs text-text-muted"
        >
            {{
                $t(
                    'Invite link — anyone who opens it first can take this ticket',
                )
            }}
            <input
                type="text"
                readonly
                :value="props.admission.invite.url"
                class="w-full rounded-controls edge-controls border-border bg-surface px-2 py-1 font-mono text-xs text-text shadow-controls-flat"
                @focus="($event.target as HTMLInputElement).select()"
            />
        </label>

        <InviteForm
            v-if="
                inviting &&
                !locked &&
                !props.eventClosed &&
                !props.admission.holderUserId &&
                !props.admission.invite
            "
            :admission-id="props.admission.id"
            @done="inviting = false"
        />

        <InputError :message="props.error" />
    </li>
</template>
