<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { page as competitionPage } from '@/routes/competition';

/** Stage tabs of a multi-stage competition; each one is a link by `?stage=`. */
const props = defineProps<{
    page: Konventix.Competition.Data.CompetitionPageData;
}>();
</script>

<template>
    <nav
        v-if="props.page.stages.length > 1"
        :aria-label="$t('Stages')"
        class="flex flex-wrap gap-1 border-b border-border"
        data-testid="stage-switcher"
    >
        <Link
            v-for="stage in props.page.stages"
            :key="stage.id"
            :href="
                competitionPage(
                    {
                        slug: props.page.event.slug,
                        competition: props.page.competition.slug,
                    },
                    { query: { stage: stage.id } },
                ).url
            "
            preserve-scroll
            :aria-current="stage.id === props.page.stageId ? 'page' : undefined"
            class="-mb-px border-b-2 px-3 py-2 text-sm font-medium focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none"
            :class="
                stage.id === props.page.stageId
                    ? 'border-accent text-text'
                    : 'border-transparent text-text-muted hover:text-text'
            "
        >
            {{ stage.name }}
            <span v-if="stage.current" class="text-xs text-text-muted">
                ({{ $t('running') }})
            </span>
            <span v-else-if="!stage.started" class="text-xs text-text-muted">
                ({{ $t('not started') }})
            </span>
        </Link>
    </nav>
</template>
