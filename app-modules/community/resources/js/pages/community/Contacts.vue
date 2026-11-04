<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import type { SocialLinks } from '../../components/connect/connect';
import ContactCard from '../../components/connect/ContactCard.vue';

/**
 * "My contacts" (#655, D-BDG-04/05): the requests waiting for an answer and
 * the accepted contacts grouped by the event they were made at, with each
 * contact's social handles. There are no direct messages here (D-BDG-05).
 */
type Person = {
    id: string;
    username: string;
    displayName: string;
    avatarUrl: string | null;
    profileUrl: string;
};

type Contact = Person & {
    tagline: string | null;
    socialLinks: SocialLinks;
    since: string | null;
};

type Group = {
    eventId: string | null;
    eventName: string | null;
    contacts: Contact[];
};

const props = defineProps<{
    incoming: Person[];
    outgoing: Person[];
    groups: Group[];
}>();

const base = '/my/contacts/';
const hasAnything = computed(
    () =>
        props.incoming.length > 0 ||
        props.outgoing.length > 0 ||
        props.groups.length > 0,
);
</script>

<template>
    <Head :title="$t('My contacts')" />

    <div
        class="mx-auto flex w-full max-w-2xl flex-col gap-8 p-6 text-text lg:p-8"
    >
        <Heading
            :title="$t('My contacts')"
            :description="
                $t(
                    'People you connected with. You see each other\'s social handles; there are no direct messages.',
                )
            "
        />

        <p v-if="!hasAnything" class="text-text-muted">
            {{
                $t(
                    'No contacts yet. Scan the QR code on a badge, or open a profile, and tap Connect.',
                )
            }}
        </p>

        <section v-if="incoming.length > 0" class="flex flex-col gap-2">
            <h2 class="text-lg font-medium">{{ $t('Requests for you') }}</h2>
            <ul class="divide-y divide-border">
                <ContactCard
                    v-for="person in incoming"
                    :key="person.id"
                    :contact="person"
                    :accept-url="`${base}${person.id}/accept`"
                    :decline-url="`${base}${person.id}/decline`"
                    :block-url="`${base}${person.id}/block`"
                />
            </ul>
        </section>

        <section v-if="outgoing.length > 0" class="flex flex-col gap-2">
            <h2 class="text-lg font-medium">{{ $t('Requests you sent') }}</h2>
            <ul class="divide-y divide-border">
                <ContactCard
                    v-for="person in outgoing"
                    :key="person.id"
                    :contact="person"
                    :withdraw-url="`${base}${person.id}/request`"
                />
            </ul>
        </section>

        <section
            v-for="group in groups"
            :key="group.eventId ?? 'elsewhere'"
            class="flex flex-col gap-2"
        >
            <h2 class="text-lg font-medium">
                {{
                    group.eventId === null
                        ? $t('Met elsewhere')
                        : group.eventName
                          ? $t('Met at :event', { event: group.eventName })
                          : $t('Met at an event')
                }}
            </h2>
            <ul class="divide-y divide-border">
                <ContactCard
                    v-for="contact in group.contacts"
                    :key="contact.id"
                    :contact="contact"
                    :remove-url="`${base}${contact.id}`"
                    :block-url="`${base}${contact.id}/block`"
                />
            </ul>
        </section>
    </div>
</template>
