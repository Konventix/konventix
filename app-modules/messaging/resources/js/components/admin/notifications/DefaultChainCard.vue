<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

/** The chain that applies while a notice type has no stages of its own. */
const props = defineProps<{
    defaultStages: Konventix.Messaging.Data.DefaultChainStageData[];
}>();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Default chain') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-2 text-sm">
            <p v-if="props.defaultStages.length === 0">
                {{
                    $t(
                        'This notice type has no default chain: without stages it reaches nobody.',
                    )
                }}
            </p>
            <p v-for="stage in props.defaultStages" :key="stage.position">
                <span class="font-medium">{{
                    $t('Stage :n', { n: String(stage.position) })
                }}</span>
                ·
                {{
                    stage.delayMinutes === 0
                        ? $t('at once')
                        : $t('after :minutes minutes', {
                              minutes: String(stage.delayMinutes),
                          })
                }}
                <template v-if="stage.pauseAtNight">
                    · {{ $t('nights not counted') }}
                </template>
                · {{ stage.targets.join(', ') }}
                <template v-if="stage.brandOnly">
                    ·
                    {{ $t('only for notices of a brand') }}
                </template>
            </p>
        </CardContent>
    </Card>
</template>
