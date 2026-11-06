<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { tournaments } from '@/routes/competition/event';
import { formatEventDateTime } from './eventTime';
import { formatLabel, statusLabel, teamSizeLabel } from './labels';

/** Title block of a competition's public page: link back, heading, status line. */
const props = defineProps<{
    page: Konventix.Competition.Data.CompetitionPageData;
}>();
</script>

<template>
    <div class="flex flex-col gap-2">
        <Link
            :href="tournaments(props.page.event.slug).url"
            class="text-sm text-text-muted underline-offset-4 hover:underline"
        >
            {{
                $t('All tournaments – :event', {
                    event: props.page.event.name,
                })
            }}
        </Link>
        <Heading
            as="h1"
            :title="props.page.competition.name"
            :description="`${props.page.competition.disciplineName} · ${teamSizeLabel(props.page.competition.teamSize)} · ${formatLabel(props.page.competition.format)}`"
        />
        <p class="text-sm text-text">
            <span
                :class="
                    props.page.competition.status === 'cancelled'
                        ? 'text-danger'
                        : 'text-text'
                "
                >{{ statusLabel(props.page.competition.status) }}</span
            >
            ·
            <template v-if="props.page.competition.maxEntrants !== null">{{
                $t(':count / :max teams', {
                    count: String(props.page.competition.entrants),
                    max: String(props.page.competition.maxEntrants),
                })
            }}</template>
            <template v-else>{{
                $tChoice(
                    '{1} :count team|[0,*] :count teams',
                    props.page.competition.entrants,
                )
            }}</template>
            <template v-if="props.page.competition.startsAt">
                ·
                {{
                    $t('Start :time', {
                        time: formatEventDateTime(
                            props.page.competition.startsAt,
                            props.page.event.timezone,
                        ),
                    })
                }}
            </template>
        </p>
    </div>
</template>
