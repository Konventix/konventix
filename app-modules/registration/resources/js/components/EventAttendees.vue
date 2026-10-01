<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight } from '@lucide/vue';
import { useId } from 'vue';

/**
 * Registration's second contribution to Event's `event.landing` slot
 * (ADR-0064): who is coming. `listing` is null when the event's switch is
 * `off`, and then nothing renders — the count is not computed either, see
 * `RegistrationServiceProvider::registerSlots()`.
 *
 * The count shows under the event's switch alone; names need the person's
 * own opt-in too, and for a `members` list a signed-in viewer
 * (`listing.namesVisible`). A name is the username and nothing else, and
 * links to the person's page only where Community is active — the server
 * decided both, this component only renders what it was handed.
 */
const props = defineProps<{
    listing: Konventix.Registration.Data.EventAttendeesData | null;
}>();

const headingId = useId();
</script>

<template>
    <section
        v-if="props.listing"
        class="flex flex-col gap-3"
        :aria-labelledby="headingId"
    >
        <h2 :id="headingId" class="text-lg font-medium">
            {{ $t('Who’s coming') }}
        </h2>

        <p class="text-text-muted" data-test="attendee-count">
            {{
                $tChoice(
                    '{1} :count attendee so far.|[0,*] :count attendees so far.',
                    props.listing.count,
                )
            }}
        </p>

        <ul
            v-if="props.listing.namesVisible && props.listing.attendees.length"
            class="flex flex-wrap gap-2"
        >
            <li
                v-for="attendee in props.listing.attendees"
                :key="attendee.username"
            >
                <Link
                    v-if="attendee.profileUrl"
                    :href="attendee.profileUrl"
                    class="inline-block rounded-controls-pill edge-controls border-border bg-surface-raised px-3 py-1 text-sm text-text shadow-controls-flat transition hover:border-accent"
                >
                    {{ attendee.username }}
                </Link>
                <span
                    v-else
                    class="inline-block rounded-controls-pill edge-controls border-border bg-surface-raised px-3 py-1 text-sm text-text shadow-controls-flat"
                >
                    {{ attendee.username }}
                </span>
            </li>
        </ul>

        <p v-if="!props.listing.namesVisible" class="text-sm">
            <Link
                :href="props.listing.url"
                class="inline-flex items-center gap-1 text-accent underline-offset-4 hover:underline"
            >
                {{ $t('Sign in to see who is coming') }}
                <ArrowRight class="size-4" aria-hidden="true" />
            </Link>
        </p>
        <p
            v-else-if="
                props.listing.namedCount > props.listing.attendees.length
            "
            class="text-sm"
        >
            <Link
                :href="props.listing.url"
                class="inline-flex items-center gap-1 text-accent underline-offset-4 hover:underline"
            >
                {{
                    $tChoice(
                        '{1} See the name|[0,*] See all :count names',
                        props.listing.namedCount,
                        { count: String(props.listing.namedCount) },
                    )
                }}
                <ArrowRight class="size-4" aria-hidden="true" />
            </Link>
        </p>
    </section>
</template>
