<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { RefreshCw } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, nextTick, ref, useId, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { formatTime } from '@/lib/datetime';
import PlanHighlightRings from '../plan/PlanHighlightRings.vue';
import PlanListView from '../plan/PlanListView.vue';
import PlanPlacesOutline from '../plan/PlanPlacesOutline.vue';
import PlanSeatLabels from '../plan/PlanSeatLabels.vue';
import PublicSeatCard from '../plan/PublicSeatCard.vue';
import {
    highlightedSeats,
    ownPlaceLabels,
    placeCounts,
    rowBlockStateTexts,
    rowBlockTitles,
    sceneAvailability,
    seatCardOf,
    seatCardProfileUrl,
    seatNameWords,
    shownPlan,
    shownSeatNames,
    viewerSeatNames,
} from '../plan/publicSeatplan';
import PublicSeatplanLegend from '../plan/PublicSeatplanLegend.vue';
import SeatPlanScene from '../plan/SeatPlanScene.vue';
import { IDENTITY_ORIENTATION } from '../plan/transform';
import type { InspectAnchor } from '../plan/usePlaceKeyboard';
import { usePublicSeatplan } from '../plan/usePublicSeatplan';

/**
 * The `public-seatplan` static-page block (D-RES-07): one published plan of
 * one event, read-only, on a composed page — free, taken and unavailable
 * places in the categories' colours, a key, an accessible list of every
 * place behind a button, and for a signed-in ticket holder their own place
 * and the way to the booking picker.
 *
 * The props are tiny and the same for every viewer
 * (`Konventix\Resources\Blocks\PublicSeatplanBlock::resolve()`): the plan has
 * up to ~2000 elements, so geometry and occupancy are fetched after mount
 * from the two cached endpoints the props name, and the viewer's own seat
 * from a third that only a signed-in viewer asks (`usePublicSeatplan.ts`).
 * The server render and the guest page cache hold the heading and a
 * placeholder, never a count.
 *
 * `found: false` — an unknown, unpublished or unlisted plan, another brand's
 * — renders nothing, like the other event blocks. A plan withdrawn since the
 * page was rendered says so rather than leaving a hole.
 *
 * Accessibility (ADR-0055, BFSG): the plan is a picture with a description;
 * the list of every place with its state in words is the alternative, one
 * real button before the picture (`aria-expanded`, focus moves into the list
 * when it opens). The summary line is text, not a live region — it does not
 * tick; the own-seat line is a polite status, because it arrives after load.
 *
 * Names (ADR-0089): where the event lets people who agreed be named, the
 * occupancy answer carries their handles, and the block writes each on its
 * place, adds it to the place's tooltip and accessible name and to the list
 * (a link where a visitor may open the profile). Nobody else is named, and
 * the line under the plan says so. The props still carry none of it — the
 * names come with the occupancy, after mount, the same for every viewer.
 *
 * Row tickets (ADR-0090, D-RES-14): the places a row ticket holds are blocked,
 * and the occupancy says which ones are one ticket's. Their tooltip, name and
 * list entry read "Blocked by row ticket" — with the buyer's group name and the
 * handle of the person who picked the seat only where the event lets the plan
 * name people (the server leaves both out otherwise). The viewer's own row is
 * outlined and named in a line of text; their own picked seat stays "Yours".
 *
 * The seat card (D-RES-16, ADR-0093): a click or tap on a place — or Enter on
 * a focused one, or on a place's label in the list — opens a card with its
 * label, category and state, the handle of whoever has it (only where the plan
 * names people, ADR-0089), the row ticket it belongs to (the row's label and,
 * under the event's switch, the group name) and a link to the occupant's
 * profile. The card is built from the answers the plan is drawn from and holds
 * nothing of its own, so it can show no more than the tooltip and the list do.
 * A guest's link is the shared answer's; for a signed-in viewer the block asks
 * `profileLinksUrl` once per handle for the links *that viewer* may follow
 * (D-RES-18) and shows the guest link until the answer arrives. The list
 * view's handles follow the same rule (D-RES-19): while the list is open the
 * block asks for every handle on it, in chunks the endpoint takes, and again
 * when a refresh replaces the names. A guest asks nothing, and a failure leaves
 * the guest links.
 *
 * An ended event (`ended` on the plan answer): the plan is a record now, so
 * "free" stops being a promise. The summary says how many places were taken,
 * and neither it nor the key appears when nobody is known to have sat anywhere,
 * because "270 of 270 are free" would be read as an empty hall. There is
 * nothing left to refresh either.
 *
 * The props are `Konventix.Resources.Data.PublicSeatplanResolvedData`,
 * spelled out because the SFC compiler cannot expand a global namespace
 * type inside `defineProps<>`.
 */
const props = defineProps<{
    found: boolean;
    planName: string | null;
    floorLabel: string | null;
    showLegend: boolean;
    showStations: boolean;
    showAnnotations: boolean;
    planUrl: string | null;
    occupancyUrl: string | null;
    mineUrl: string | null;
    /** Absent on a page cached before the seat card: guests are unaffected, a member keeps the guest links. */
    profileLinksUrl?: string | null;
    /** Handles to ring on the plan (#815, the match page's seat plan link): only seats the plan already names. */
    highlightHandles?: string[];
}>();

const page = usePage();
const signedIn = computed(() => page.props.auth?.user != null);

const headingId = useId();
const listId = useId();

const seatplan = usePublicSeatplan(
    () =>
        props.found &&
        props.planUrl !== null &&
        props.occupancyUrl !== null &&
        props.mineUrl !== null
            ? {
                  plan: props.planUrl,
                  occupancy: props.occupancyUrl,
                  mine: props.mineUrl,
                  profileLinks: props.profileLinksUrl ?? null,
              }
            : null,
    () => signedIn.value,
);

const plan = computed(() =>
    seatplan.plan.value === null
        ? null
        : shownPlan(seatplan.plan.value.plan, {
              stations: props.showStations,
              annotations: props.showAnnotations,
          }),
);
const categories = computed(() => seatplan.plan.value?.categories ?? []);
const availability = computed(() =>
    plan.value === null
        ? {}
        : sceneAvailability(
              plan.value,
              seatplan.occupancy.value,
              seatplan.ownPlaceIds.value,
          ),
);
const seatNames = computed(() =>
    plan.value === null
        ? {}
        : shownSeatNames(
              plan.value,
              seatplan.occupancy.value,
              seatplan.names.value,
              seatplan.rowBlocks.value,
          ),
);
const seatWords = computed(() =>
    plan.value === null
        ? {}
        : seatNameWords(
              plan.value,
              seatplan.occupancy.value,
              seatplan.names.value,
              seatplan.rowBlocks.value,
          ),
);
const rowTitles = computed(() =>
    plan.value === null
        ? {}
        : rowBlockTitles(
              plan.value,
              seatplan.occupancy.value,
              seatplan.rowBlocks.value,
              seatplan.names.value,
          ),
);
const rowStateTexts = computed(() =>
    plan.value === null
        ? {}
        : rowBlockStateTexts(
              plan.value,
              seatplan.occupancy.value,
              seatplan.rowBlocks.value,
          ),
);
const counts = computed(() =>
    plan.value === null
        ? { free: 0, occupied: 0, blocked: 0, rowBlocked: 0, total: 0 }
        : placeCounts(
              plan.value,
              seatplan.occupancy.value,
              seatplan.rowBlocks.value,
          ),
);
const highlighted = computed(() =>
    plan.value === null || (props.highlightHandles ?? []).length === 0
        ? []
        : highlightedSeats(
              plan.value,
              seatNames.value,
              props.highlightHandles ?? [],
          ),
);
const highlightedPlaceIds = computed(() =>
    highlighted.value.map((seat) => seat.placeId),
);
const ownLabels = computed(() =>
    plan.value === null
        ? []
        : ownPlaceLabels(plan.value, seatplan.ownPlaceIds.value),
);
const heading = computed(() =>
    props.floorLabel
        ? `${props.planName ?? ''} — ${props.floorLabel}`
        : (props.planName ?? ''),
);
const ended = computed(() => seatplan.plan.value?.ended === true);
const hasRecord = computed(() => counts.value.occupied > 0);
const summary = computed(() => {
    if (ended.value) {
        return hasRecord.value
            ? trans(':occupied of :total places were taken', {
                  occupied: String(counts.value.occupied),
                  total: String(counts.value.total),
              })
            : null;
    }

    return trans(':free of :total places are free', {
        free: String(counts.value.free),
        total: String(counts.value.total),
    });
});
const description = computed(() =>
    [
        trans(
            'Seating plan :name. Free, taken and unavailable places are shown; hold Ctrl or Cmd and scroll, pinch, or use the buttons to zoom, drag to move. The button above lists every place as text.',
            { name: props.planName ?? '' },
        ),
        trans(
            'Click or tap a place for its details. With the keyboard, move between places with the arrow keys and press Enter.',
        ),
    ].join(' '),
);

/** The place whose card is open, and the element it opened from (it gets the focus back). */
const selected = ref<{
    placeId: string;
    anchor: InspectAnchor | null;
} | null>(null);

const card = computed(() =>
    selected.value === null || plan.value === null
        ? null
        : seatCardOf(
              plan.value,
              categories.value,
              seatplan.occupancy.value,
              seatplan.names.value,
              seatplan.rowBlocks.value,
              seatplan.ownPlaceIds.value,
              selected.value.placeId,
          ),
);
const cardProfileUrl = computed(() =>
    card.value === null
        ? null
        : seatCardProfileUrl(
              card.value,
              seatplan.profileLinks.value,
              signedIn.value,
          ),
);

function inspect(placeId: string, anchor: InspectAnchor | null): void {
    selected.value = { placeId, anchor };
}

function closeCard(): void {
    selected.value = null;
}

const showList = ref(false);
const listRef = ref<HTMLElement | null>(null);

/** The list's handles, each with the link this viewer may follow (D-RES-19). */
const listNames = computed(() =>
    viewerSeatNames(
        seatNames.value,
        seatplan.profileLinks.value,
        signedIn.value,
    ),
);

/**
 * The handles this viewer's links are wanted for: the open card's first (it
 * leads the first chunk), then every handle of the open list.
 * `requestProfileLinks()` asks nothing for a guest and nothing twice, and this
 * runs again when a new occupancy replaces the names (D-RES-18, D-RES-19).
 */
const wantedProfileHandles = computed(() => {
    const handles = new Set<string>();

    if (card.value?.handle) {
        handles.add(card.value.handle);
    }

    if (showList.value) {
        Object.values(seatNames.value).forEach((name) =>
            handles.add(name.username),
        );
    }

    return [...handles];
});

watch(wantedProfileHandles, (handles) => {
    void seatplan.requestProfileLinks(handles);
});

async function toggleList(): Promise<void> {
    showList.value = !showList.value;

    if (showList.value) {
        await nextTick();
        listRef.value?.focus();
    }
}
</script>

<template>
    <section
        v-if="found"
        class="flex flex-col gap-4"
        :aria-labelledby="headingId"
        data-public-seatplan
    >
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 :id="headingId" class="text-lg font-medium">{{ heading }}</h2>
            <p
                v-if="seatplan.status.value === 'ready' && summary !== null"
                class="text-sm text-text-muted"
                data-seatplan-summary
            >
                {{ summary }}
            </p>
        </div>

        <div
            v-if="seatplan.status.value === 'loading'"
            class="h-[40vh] animate-pulse rounded-surfaces edge-surfaces border-border bg-surface-muted"
            role="status"
            :aria-label="$t('Loading the seating plan')"
        />

        <p
            v-else-if="seatplan.status.value === 'unavailable'"
            class="text-sm text-text-muted"
            role="status"
        >
            {{ $t('This seating plan is not available right now.') }}
        </p>

        <div
            v-else-if="seatplan.status.value === 'error' || plan === null"
            class="flex flex-wrap items-center gap-3"
            role="alert"
        >
            <p class="text-sm text-text-muted">
                {{ $t('The seating plan could not be loaded.') }}
            </p>
            <Button type="button" variant="outline" @click="seatplan.load()">
                {{ $t('Try again') }}
            </Button>
        </div>

        <template v-else>
            <PublicSeatplanLegend
                v-if="showLegend && (!ended || hasRecord)"
                :categories="categories"
                :counts="counts"
                :has-own="seatplan.ownPlaceIds.value.length > 0"
                :has-own-row="seatplan.ownRowPlaceIds.value.length > 0"
            />

            <div class="flex flex-wrap items-center gap-3">
                <Button
                    type="button"
                    variant="outline"
                    :aria-pressed="showList"
                    :aria-expanded="showList"
                    :aria-controls="listId"
                    @click="toggleList"
                >
                    {{ showList ? $t('Hide the list') : $t('Show as list') }}
                </Button>
            </div>

            <SeatPlanScene
                :plan="plan"
                :categories="categories"
                :availability="availability"
                :description="description"
                :names="seatWords"
                :titles="rowTitles"
                readonly
                inspectable
                @inspect="inspect"
            >
                <template #overlay="{ pxPerUnit, zoom }">
                    <PlanPlacesOutline
                        v-if="seatplan.ownRowPlaceIds.value.length > 0"
                        :document="plan.document"
                        :place-ids="seatplan.ownRowPlaceIds.value"
                        :label="$t('Your row')"
                        :orientation="IDENTITY_ORIENTATION"
                        :px-per-unit="pxPerUnit"
                        :zoom="zoom"
                    />
                    <PlanHighlightRings
                        v-if="highlightedPlaceIds.length > 0"
                        :document="plan.document"
                        :place-ids="highlightedPlaceIds"
                        :px-per-unit="pxPerUnit"
                        :zoom="zoom"
                    />
                    <PlanSeatLabels
                        v-if="seatplan.namesEnabled.value"
                        :document="plan.document"
                        :words="seatWords"
                        :orientation="IDENTITY_ORIENTATION"
                        :px-per-unit="pxPerUnit"
                        :zoom="zoom"
                    />
                </template>
            </SeatPlanScene>

            <p
                v-if="seatplan.namesEnabled.value"
                class="text-xs text-text-muted"
                data-seatplan-names-note
            >
                {{
                    seatplan.attendeeNames.value
                        ? $t(
                              'Signed-in attendees see the username on every occupied place, never a real name.',
                          )
                        : $t(
                              'Usernames are shown only for guests who agreed to it.',
                          )
                }}
            </p>

            <div
                class="flex flex-wrap items-center gap-x-4 gap-y-2"
                aria-live="polite"
                data-seatplan-own
            >
                <p
                    v-if="(props.highlightHandles ?? []).length > 0"
                    class="text-sm font-medium text-accent"
                    data-seatplan-highlighted
                >
                    {{
                        highlighted.length > 0
                            ? $t('Players of the match on this plan: :seats', {
                                  seats: highlighted
                                      .map(
                                          (seat) =>
                                              `@${seat.username} (${seat.label})`,
                                      )
                                      .join(', '),
                              })
                            : $t(
                                  'None of the players of the match is shown on this plan.',
                              )
                    }}
                </p>
                <template v-if="ownLabels.length > 0">
                    <p class="text-sm font-medium text-success">
                        {{
                            ownLabels.length === 1
                                ? $t('Your place: :places', {
                                      places: ownLabels.join(', '),
                                  })
                                : $t('Your places: :places', {
                                      places: ownLabels.join(', '),
                                  })
                        }}
                    </p>
                </template>
                <p
                    v-if="seatplan.ownRowPlaceIds.value.length > 0"
                    class="text-sm font-medium text-text"
                    data-seatplan-own-row
                >
                    {{
                        $t(
                            'Your row ticket’s row is outlined on the plan: :count places.',
                            {
                                count: String(
                                    seatplan.ownRowPlaceIds.value.length,
                                ),
                            },
                        )
                    }}
                </p>
                <Link
                    v-if="seatplan.pickerUrl.value"
                    :href="seatplan.pickerUrl.value"
                    class="text-sm font-medium underline underline-offset-4"
                >
                    {{ $t('Go to the seat picker') }}
                </Link>
            </div>

            <section
                v-if="showList"
                :id="listId"
                ref="listRef"
                tabindex="-1"
                class="flex flex-col gap-3 outline-none"
                :aria-label="$t('Every place of the seating plan')"
            >
                <PlanListView
                    :plan="plan"
                    :categories="categories"
                    :availability="availability"
                    :names="listNames"
                    :state-texts="rowStateTexts"
                    inspectable
                    @inspect="inspect"
                />
            </section>

            <PublicSeatCard
                :card="card"
                :anchor="selected?.anchor ?? null"
                :profile-url="cardProfileUrl"
                @close="closeCard"
            />

            <div
                v-if="!ended"
                class="flex flex-wrap items-center gap-3 text-xs text-text-muted"
                data-seatplan-freshness
            >
                <span v-if="seatplan.loadedAt.value">
                    {{
                        $t('As of :time', {
                            time: formatTime(
                                seatplan.loadedAt.value.toISOString(),
                            ),
                        })
                    }}
                </span>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    :disabled="seatplan.refreshing.value"
                    @click="seatplan.refresh()"
                >
                    <RefreshCw class="size-3.5" aria-hidden="true" />
                    {{ $t('Refresh') }}
                </Button>
            </div>
        </template>
    </section>
</template>
