<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight } from '@lucide/vue';
import { computed, useId } from 'vue';
import { formatDateTime } from '@/lib/datetime';
import OfferPrice from './OfferPrice.vue';

/**
 * Registration's contribution to Event's `event.landing` slot: what a
 * visitor can sign up for, and the only route from a brand's public pages
 * into the registration flow.
 *
 * The offers arrive as props resolved server-side (see
 * `RegistrationServiceProvider::registerSlots()`), so the call to action is
 * in the first paint rather than one fetch later.
 *
 * Both `/register` routes require an account (D-REG-08). That is not said
 * here: the link goes to the form, and `auth` sends a signed-out visitor
 * through login and back. Announcing the requirement in front of the button
 * only adds a reason to stop.
 *
 * The announced start is formatted through the shared `formatDateTime()`
 * (#208): the props were rendered on a server that knows nothing about where
 * the page was opened, so the visitor's own zone is the only one the
 * announcement can honestly claim — and one implementation of that decision
 * is enough (#237).
 *
 * #218: an offer that is not on sale yet is announced, not linked — there is
 * nothing to click until the window opens, and a link that leads to a refusal
 * is worse than a date. It renders as a plain `<li>` rather than a disabled
 * link so it never takes focus, and the date sits in a `<time>` element with
 * the machine-readable instant beside the human wording. An offer whose sale
 * has ended never reaches this component at all.
 *
 * The `tickets-for-event` static-page block (`blocks/TicketsForEventBlock.vue`)
 * renders the same markup with its own heading, so the heading is a prop
 * defaulting to the landing page's "Register", and the heading id comes
 * from `useId()` — a composed page may carry the block twice.
 *
 * #234: the price is `OfferPrice`, once, for both branches. Until it was
 * extracted this component printed `unitAmountNet` with a tax note only
 * where the type said `net` — so a `gross` type (the B2C default) showed a
 * bare amount that was *lower* than what the visitor would pay, beside a
 * Commerce card on the same page showing the real end price with "incl.
 * VAT". The offers carry `endPrice` now, computed by Commerce behind
 * Platform's contract (`PublicOfferData::$endPrice`).
 */
type Offer = Konventix.Registration.Data.PublicOfferData;

// No `withDefaults` for the heading: a default is evaluated before the
// catalog answers, so the fallback "Register" is looked up in the template.
const props = defineProps<{
    offers: Offer[];
    heading?: string;
}>();

const headingId = useId();

/**
 * #821: the tickets first, then the extras ("+1 Tisch") under their own
 * heading — an extra is booked only with an own ticket, and the list says so
 * instead of offering it as one more ticket.
 */
const groups = computed(() =>
    [
        {
            key: 'tickets',
            extras: false,
            offers: props.offers.filter((offer) => !offer.isAddOn),
        },
        {
            key: 'extras',
            extras: true,
            offers: props.offers.filter((offer) => offer.isAddOn),
        },
    ].filter((group) => group.offers.length > 0),
);

/*
 * #446: on a phone the price sits under the name, and from `sm` it stands
 * beside it in a capped column that wraps. A `shrink-0 whitespace-nowrap`
 * price grew wider than the card with the §19 UStG note and covered the name.
 */
const OFFER_BODY =
    'flex min-w-0 flex-1 flex-col gap-1 sm:flex-row sm:items-center sm:gap-4';
const OFFER_NAME = 'flex min-w-0 flex-col gap-0.5 sm:flex-1';
const OFFER_PRICE = 'text-sm text-text-muted sm:max-w-[45%] sm:text-right';
</script>

<template>
    <section
        v-if="props.offers.length > 0"
        class="flex flex-col gap-3"
        :aria-labelledby="headingId"
    >
        <h2 :id="headingId" class="text-lg font-medium">
            {{ props.heading ?? $t('Register') }}
        </h2>

        <template v-for="group in groups" :key="group.key">
            <div
                v-if="group.extras"
                class="flex flex-col gap-1 pt-2"
                data-test="offer-extras"
            >
                <h3 class="text-base font-medium">
                    {{ $t('Extras for your registration') }}
                </h3>
                <p class="text-sm text-text-muted">
                    {{
                        $t('Only together with your own ticket for this event.')
                    }}
                </p>
            </div>
            <ul class="flex flex-col gap-3">
                <li
                    v-for="offer in group.offers"
                    :key="offer.registrationTypeId"
                >
                    <Link
                        v-if="offer.onSale"
                        :href="offer.url"
                        class="flex items-center gap-4 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat transition hover:border-accent"
                    >
                        <span :class="OFFER_BODY">
                            <span :class="OFFER_NAME">
                                <span class="font-medium break-words text-text">
                                    {{ offer.name }}
                                </span>
                                <span
                                    v-if="offer.requiresApproval"
                                    class="text-sm text-text-muted"
                                >
                                    {{ $t('Reviewed before it is confirmed') }}
                                </span>
                            </span>

                            <OfferPrice
                                :price="offer.price"
                                :end-price="offer.endPrice"
                                :door="offer.door"
                                :class="OFFER_PRICE"
                            />
                        </span>

                        <ArrowRight
                            class="size-4 shrink-0 text-text-muted"
                            aria-hidden="true"
                        />
                    </Link>

                    <div
                        v-else
                        class="flex items-center gap-4 rounded-surfaces edge-surfaces-dashed border-border p-4"
                    >
                        <span :class="OFFER_BODY">
                            <span :class="OFFER_NAME">
                                <span class="font-medium break-words text-text">
                                    {{ offer.name }}
                                </span>
                                <span class="text-sm text-text-muted">
                                    <template v-if="offer.salesStart">
                                        {{ $t('Sale starts') }}
                                        <time :datetime="offer.salesStart">
                                            {{
                                                formatDateTime(
                                                    offer.salesStart,
                                                    {
                                                        dateStyle: 'long',
                                                    },
                                                )
                                            }}
                                        </time>
                                    </template>
                                    <template v-else>{{
                                        $t('Not on sale')
                                    }}</template>
                                </span>
                            </span>

                            <OfferPrice
                                :price="offer.price"
                                :end-price="offer.endPrice"
                                :door="offer.door"
                                :class="OFFER_PRICE"
                            />
                        </span>
                    </div>
                </li>
            </ul>
        </template>
    </section>
</template>
