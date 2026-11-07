<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Lock } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { formatDateTime } from '@/lib/datetime';
import { show as showRegistration } from '@/routes/admin/registrations';
import { edit as editUser } from '@/routes/admin/users';
import { admissionStateLabel, registrationStatusLabel } from '../../lib/labels';

/**
 * The two fact blocks of the console ticket page (D-ATT-05): state, validity,
 * holder, lock and buyer on the left, the registration on the right. Pure
 * display of the ticket the page was given.
 */
const props = defineProps<{
    ticket: Konventix.Admission.Data.TicketDetailData;
}>();

const validity = computed(() => {
    const { validFrom, validUntil } = props.ticket;

    if (validFrom === null && validUntil === null) {
        return trans('Every event day');
    }

    const from =
        validFrom === null
            ? trans('from the start')
            : formatDateTime(validFrom);
    const until =
        validUntil === null ? trans('the end') : formatDateTime(validUntil);

    return `${from} – ${until}`;
});
</script>

<template>
    <section class="grid grid-cols-1 gap-4 md:grid-cols-2">
        <dl
            class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-2 rounded-lg border border-border p-4 text-sm wrap-anywhere"
        >
            <dt class="text-text-muted">{{ $t('State') }}</dt>
            <dd>
                {{ admissionStateLabel(ticket.state) }}
                <span v-if="ticket.canCheckOut" class="text-success">
                    · {{ $t('in today') }}
                </span>
            </dd>
            <dt class="text-text-muted">{{ $t('Valid') }}</dt>
            <dd>{{ validity }}</dd>
            <dt class="text-text-muted">{{ $t('Holder') }}</dt>
            <dd>
                <Link
                    v-if="ticket.holderUserId !== null"
                    :href="editUser(ticket.holderUserId).url"
                    class="underline-offset-4 hover:underline"
                >
                    {{ ticket.holderName ?? $t('Unnamed holder') }}
                </Link>
                <span v-else class="text-text-muted">{{
                    $t('Unassigned')
                }}</span>
                <span v-if="ticket.holderUsername" class="text-text-muted">
                    @{{ ticket.holderUsername }}
                </span>
            </dd>
            <template v-if="ticket.locks.length > 0">
                <dt class="text-text-muted">{{ $t('Ticket lock') }}</dt>
                <dd class="flex flex-col items-start gap-1">
                    <span
                        class="inline-flex items-center gap-1 rounded-full bg-warning/15 px-2 py-0.5 text-xs font-medium text-warning"
                    >
                        <Lock class="size-3" aria-hidden="true" />
                        {{ $t('Ticket locked') }}
                    </span>
                    <span
                        v-for="lock in ticket.locks"
                        :key="`${lock.originModule}:${lock.reason}:${lock.label}`"
                    >
                        {{ $t('Locked by :label', { label: lock.label }) }}
                        <span
                            v-if="lock.lockedAt !== null"
                            class="text-text-muted"
                        >
                            ·
                            {{
                                $t('since :date', {
                                    date: formatDateTime(lock.lockedAt),
                                })
                            }}
                        </span>
                    </span>
                    <span class="text-text-muted">
                        {{ $t('Its holder cannot change while it is locked.') }}
                    </span>
                </dd>
            </template>
            <dt class="text-text-muted">{{ $t('Buyer') }}</dt>
            <dd>
                <Link
                    v-if="ticket.buyerUserId !== null"
                    :href="editUser(ticket.buyerUserId).url"
                    class="underline-offset-4 hover:underline"
                >
                    {{ ticket.buyerName ?? $t('Unnamed buyer') }}
                </Link>
                <span v-else class="text-text-muted">{{
                    $t('No buyer on record')
                }}</span>
                <span v-if="ticket.buyerUsername" class="text-text-muted">
                    @{{ ticket.buyerUsername }}
                </span>
            </dd>
        </dl>

        <dl
            class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-2 rounded-lg border border-border p-4 text-sm wrap-anywhere"
        >
            <template v-if="ticket.registrationId !== null">
                <dt class="text-text-muted">{{ $t('Registration') }}</dt>
                <dd>
                    <Link
                        :href="showRegistration(ticket.registrationId).url"
                        class="font-mono underline-offset-4 hover:underline"
                        :aria-label="
                            $t('Registration :id', {
                                id: ticket.registrationShortId ?? '',
                            })
                        "
                    >
                        {{ ticket.registrationShortId }}
                    </Link>
                </dd>
                <dt class="text-text-muted">{{ $t('Type') }}</dt>
                <dd>
                    {{ ticket.registrationTypeName ?? $t('Not known yet') }}
                </dd>
                <dt class="text-text-muted">{{ $t('Status') }}</dt>
                <dd>
                    {{
                        ticket.registrationStatus === null
                            ? $t('Not known yet')
                            : registrationStatusLabel(ticket.registrationStatus)
                    }}
                </dd>
            </template>
            <template v-else>
                <dt class="text-text-muted">{{ $t('Registration') }}</dt>
                <dd class="text-text-muted">
                    {{
                        $t('None — a crew ticket (:role)', {
                            role: ticket.role,
                        })
                    }}
                </dd>
            </template>
        </dl>
    </section>
</template>
