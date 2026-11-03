<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDateTime, withZoneName } from '@/lib/datetime';
import { acknowledge } from '@/routes/messaging/notices';
import NoticeAcknowledgement from './NoticeAcknowledgement.vue';

/**
 * Who a notice told, stage by stage, when the next stage is due, and who
 * acknowledged it (#649 AP3, D-ESC-11, D-NTF-04) — Support's escalation card,
 * generalised and reusable: a module page that shows a subject (a request, an
 * order) passes the timelines `Notices\NoticeStates::timelinesOf()` built for
 * it. Renders nothing for a subject no notice was raised about.
 *
 * `timezone`, when given, is the zone the chain's night pause counts in (the
 * subject's brand, or the application's for a subject without one): the next
 * stage is then shown on that clock with the zone named, because "08:00" only
 * means "after the night" there (Support's escalation card did the same).
 */
const props = defineProps<{
    timelines: Konventix.Messaging.Data.NoticeTimelineData[];
    timezone?: string;
}>();

function formatNextStageAt(nextStageAt: string): string {
    return props.timezone === undefined
        ? formatDateTime(nextStageAt)
        : formatDateTime(nextStageAt, {
              ...withZoneName,
              timeZone: props.timezone,
          });
}
</script>

<template>
    <Card v-if="props.timelines.length > 0">
        <CardHeader>
            <CardTitle>{{ $t('Notified') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-5 text-sm">
            <section
                v-for="timeline in props.timelines"
                :key="timeline.id"
                class="flex flex-col gap-3"
                :aria-label="timeline.typeLabel"
            >
                <p class="text-xs text-text-muted">
                    {{ timeline.typeLabel }} ·
                    <time :datetime="timeline.raisedAt">{{
                        formatDateTime(timeline.raisedAt)
                    }}</time>
                </p>
                <div
                    v-for="stage in timeline.stages"
                    :key="stage.position"
                    class="flex flex-col gap-1"
                >
                    <p class="font-medium">
                        {{ $t('Stage :n', { n: String(stage.position) }) }}
                        <span class="font-normal text-text-muted">
                            <time :datetime="stage.reachedAt">{{
                                formatDateTime(stage.reachedAt)
                            }}</time>
                        </span>
                    </p>
                    <ul
                        v-if="stage.notified.length > 0"
                        class="list-inside list-disc"
                    >
                        <li
                            v-for="(name, index) in stage.notified"
                            :key="`n-${index}`"
                        >
                            {{ name }}
                        </li>
                    </ul>
                    <p v-else class="text-xs text-warning">
                        {{
                            stage.onCallGap
                                ? $t(
                                      'Nobody was on call; the next stage followed at once.',
                                  )
                                : $t('Nobody was notified at this stage.')
                        }}
                    </p>
                    <template v-if="stage.skipped.length > 0">
                        <p class="text-xs text-text-muted">
                            {{ $t('Skipped (no access)') }}
                        </p>
                        <ul
                            class="list-inside list-disc text-xs text-text-muted"
                        >
                            <li
                                v-for="(name, index) in stage.skipped"
                                :key="`s-${index}`"
                            >
                                {{ name }}
                            </li>
                        </ul>
                    </template>
                </div>
                <p v-if="timeline.nextStageAt" class="text-xs text-text-muted">
                    {{
                        $t('Next stage at :time', {
                            time: formatNextStageAt(timeline.nextStageAt),
                        })
                    }}
                </p>
                <NoticeAcknowledgement
                    :state="timeline.state"
                    :url="acknowledge({ notice: timeline.id }).url"
                />
            </section>
        </CardContent>
    </Card>
</template>
