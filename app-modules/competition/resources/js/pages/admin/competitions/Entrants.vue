<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import {
    checkIn as competitionCheckIn,
    desk as competitionDesk,
} from '@/routes/admin/competitions';
import { mayAddEntry } from '../../../components/admin/addEntry';
import AddEntryPanel from '../../../components/admin/AddEntryPanel.vue';
import EnteredRostersSection from '../../../components/admin/EnteredRostersSection.vue';
import IncompleteRostersSection from '../../../components/admin/IncompleteRostersSection.vue';
import {
    entrantStateLabel,
    withdrawalReasonLabel,
} from '../../../components/public/labels';

/**
 * The field of one competition (design §5.2, §5.4, §5.5).
 *
 * The screen exists for **§5.4's prompt**: once signup is closed, every
 * incomplete roster is listed with the two choices the design names — fill it
 * up from the interested list, or decline it and free the slot. `start`
 * refuses while any incomplete entrant is left, so this is not a screen the
 * organizer can click past; it is the one that unblocks the tournament.
 *
 * Filling is a multi-select over the interested list rather than a search
 * box, because that list is short, ordered by who spoke up first, and carries
 * the note each person wrote about what they can play.
 *
 * With `ManageEntrants` every roster opens into the organizer's powers of
 * §5.2 — rename, add a player found by search, remove, move
 * (`TeamRosterEditor`); a refusal comes back as an error on `entrant`. Above
 * the lists, "Add an entry" enters a person who has none (`AddEntryPanel`, #680).
 *
 * Names come from `ParticipantProfile` on the server. Console copy is
 * English.
 *
 * a11y: each checkbox has a real `<label>`, and the two decisions are
 * `<button>`s with text, not icons — `.ai/rules/js.md`.
 */
const props = defineProps<{
    competition: {
        id: string;
        name: string;
        status: string;
        teamSize: number;
        maxEntrants: number | null;
        /** A running Swiss stage still takes a late entry (#793). */
        lateEntryOpen?: boolean;
        /** Why a drawn Swiss stage takes no late entry, in the server's words (#797). */
        lateEntryReason?: string | null;
    };
    entrants: Konventix.Competition.Data.EntrantRosterRowData[];
    interested: Konventix.Competition.Data.EntrantInterestedData[];
    teams: { id: string; name: string }[];
    canManage: boolean;
    people?: Konventix.Competition.Data.PersonOptionData[];
}>();

const page = usePage();

const refusal = computed(
    () => (page.props.errors as Record<string, string | undefined>).entrant,
);

const editing = ref<string | null>(null);

const incomplete = computed(() =>
    props.entrants.filter((entrant) => entrant.state === 'incomplete'),
);

const active = computed(() =>
    props.entrants.filter(
        (entrant) =>
            entrant.state === 'registered' || entrant.state === 'checked_in',
    ),
);

const gone = computed(() =>
    props.entrants.filter(
        (entrant) =>
            entrant.state === 'withdrawn' || entrant.state === 'disqualified',
    ),
);
</script>

<template>
    <Head :title="$t('Entrants — :name', { name: props.competition.name })" />

    <div class="flex w-full flex-col gap-6 p-4">
        <Heading
            as="h1"
            :title="$t('Entrants — :name', { name: props.competition.name })"
            :description="
                $t(
                    'Team size :size. :full full roster(s), :incomplete incomplete.',
                    {
                        size: String(props.competition.teamSize),
                        full: String(active.length),
                        incomplete: String(incomplete.length),
                    },
                )
            "
        />

        <p class="flex flex-wrap gap-4 text-sm">
            <Link
                :href="competitionDesk(props.competition.id).url"
                class="underline underline-offset-4 hover:text-accent"
            >
                {{ $t('Tournament desk') }}
            </Link>
            <Link
                :href="competitionCheckIn(props.competition.id).url"
                class="underline underline-offset-4 hover:text-accent"
            >
                {{ $t('Check-in desk') }}
            </Link>
        </p>

        <AddEntryPanel
            v-if="
                props.canManage &&
                mayAddEntry(
                    props.competition.status,
                    props.competition.lateEntryOpen,
                    props.competition.lateEntryReason ?? null,
                )
            "
            :competition-id="props.competition.id"
            :team-size="props.competition.teamSize"
            :people="props.people ?? []"
        />
        <p
            v-else-if="props.canManage && props.competition.lateEntryReason"
            class="text-sm text-text-muted"
            role="status"
        >
            {{ $t('No entry can be added now.') }}
            {{ props.competition.lateEntryReason }}
        </p>

        <InputError :message="refusal" role="alert" />

        <IncompleteRostersSection
            v-if="incomplete.length > 0"
            v-model:editing="editing"
            :entrants="incomplete"
            :interested="props.interested"
            :teams="props.teams"
            :people="props.people ?? []"
            :can-manage="props.canManage"
        />

        <EnteredRostersSection
            v-model:editing="editing"
            :entrants="active"
            :competition-status="props.competition.status"
            :teams="props.teams"
            :people="props.people ?? []"
            :can-manage="props.canManage"
        />

        <section v-if="gone.length > 0" class="flex flex-col gap-2">
            <h2 class="text-lg font-medium text-text">
                {{ $t('No longer in the field') }}
            </h2>

            <ul class="flex flex-col gap-1 text-sm text-text-muted">
                <li v-for="entrant in gone" :key="entrant.id">
                    {{ entrant.teamName }} —
                    {{ entrantStateLabel(entrant.state) }}
                    <template v-if="entrant.withdrawalReason">
                        ({{
                            withdrawalReasonLabel(entrant.withdrawalReason)
                        }})</template
                    >
                </li>
            </ul>
        </section>
    </div>
</template>
