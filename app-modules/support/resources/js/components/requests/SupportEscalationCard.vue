<script setup lang="ts">
import { computed } from 'vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDateTime, withZoneName } from '@/lib/datetime';

/**
 * Who the escalation told about this report, stage by stage, and when the
 * next stage is due. Renders nothing for a report that never escalated.
 */
const props = defineProps<{
    escalations: Konventix.Support.Data.SupportEscalationRowData[];
    nextEscalationAt: string | null;
    /** The filing brand's zone: the one the night pause is counted in. */
    escalationTimezone: string;
}>();

const visible = computed(
    () => props.escalations.length > 0 || props.nextEscalationAt !== null,
);

function label(person: Konventix.Support.Data.SupportEscalationPersonData) {
    return person.name ?? undefined;
}
</script>

<template>
    <Card v-if="visible">
        <CardHeader>
            <CardTitle>{{ $t('Notified') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-3 text-sm">
            <div
                v-for="row in props.escalations"
                :key="row.stagePosition"
                class="flex flex-col gap-1"
            >
                <p class="font-medium">
                    {{ $t('Stage :n', { n: String(row.stagePosition) }) }}
                    <span class="font-normal text-text-muted">
                        {{ formatDateTime(row.escalatedAt) }}
                    </span>
                </p>
                <ul class="list-inside list-disc">
                    <li v-for="person in row.notified" :key="person.id">
                        {{ label(person) ?? $t('Deleted account') }}
                    </li>
                </ul>
                <template v-if="row.skipped.length > 0">
                    <p class="text-xs text-text-muted">
                        {{ $t('Skipped (no access)') }}
                    </p>
                    <ul class="list-inside list-disc text-xs text-text-muted">
                        <li v-for="person in row.skipped" :key="person.id">
                            {{ label(person) ?? $t('Deleted account') }}
                        </li>
                    </ul>
                </template>
            </div>
            <p v-if="props.nextEscalationAt" class="text-xs text-text-muted">
                {{
                    $t('Next stage at :time', {
                        time: formatDateTime(props.nextEscalationAt, {
                            ...withZoneName,
                            timeZone: props.escalationTimezone,
                        }),
                    })
                }}
            </p>
        </CardContent>
    </Card>
</template>
