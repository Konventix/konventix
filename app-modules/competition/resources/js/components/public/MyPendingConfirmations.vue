<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { page as matchPage } from '@/routes/competition/match';

/** Results the other side reported that this person's side has not answered. */
defineProps<{
    items: Konventix.Competition.Data.PendingConfirmationData[];
}>();

function confirmationHref(
    item: Konventix.Competition.Data.PendingConfirmationData,
): string | null {
    return item.eventSlug === null
        ? null
        : matchPage({
              slug: item.eventSlug,
              competition: item.competitionSlug,
              match: item.matchId,
          }).url;
}

function claim(scores: Record<number, number | null>): string {
    return Object.values(scores)
        .map((score) => (score === null ? '–' : String(score)))
        .join(' : ');
}
</script>

<template>
    <section
        class="flex flex-col gap-2 rounded-surfaces edge-surfaces border-warning p-4 shadow-surfaces-flat"
        aria-labelledby="pending-heading"
    >
        <h2 id="pending-heading" class="text-lg font-medium text-text">
            {{ $t('Results to confirm') }}
        </h2>
        <ul class="flex flex-col gap-1">
            <li
                v-for="item in items"
                :key="item.matchId"
                class="text-sm text-text"
            >
                {{
                    $t(':competition: :opponent reports :score.', {
                        competition: item.competitionName,
                        opponent: item.opponentName,
                        score: claim(item.scores),
                    })
                }}
                <Link
                    v-if="confirmationHref(item)"
                    :href="confirmationHref(item)!"
                    class="underline underline-offset-4"
                    >{{ $t('Confirm or dispute') }}</Link
                >
            </li>
        </ul>
    </section>
</template>
