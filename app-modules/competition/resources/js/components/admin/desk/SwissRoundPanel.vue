<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/composables/useConfirm';
import { pairNextRound } from '@/routes/admin/competition-stages';

/**
 * The Swiss stage's next round (#792). A Swiss round is only knowable once
 * the last one is played, so nothing draws it by itself: the desk presses the
 * button here. It is off, with the reason beside it, while a match of the
 * round is still open and after the last round.
 */
const props = defineProps<{
    stageId: string;
    swiss: Konventix.Competition.Data.DeskSwissData;
    canManage: boolean;
}>();

const ask = useConfirm();

const reason = computed(() => {
    switch (props.swiss.reason) {
        case 'round_open':
            return trans('Round :round is not finished: :count open.', {
                count: String(props.swiss.openMatches),
                round: String(props.swiss.round),
            });
        case 'last_round_played':
            return trans('All :total rounds are played.', {
                total: String(props.swiss.totalRounds),
            });
        case 'not_drawn':
            return trans('Draw the stage first.');
        default:
            return null;
    }
});

/** Where late entry stands: off, open (with the round a newcomer joins), or over. */
const lateEntry = computed(() => {
    if (props.swiss.lateEntryUntil === null) {
        return null;
    }

    return props.swiss.lateEntryOpen
        ? trans(
              'Late entry is open until round :until: somebody added now plays from round :next.',
              {
                  until: String(props.swiss.lateEntryUntil),
                  next: String(props.swiss.lateEntryNextRound ?? ''),
              },
          )
        : trans('Late entry ended with round :until.', {
              until: String(props.swiss.lateEntryUntil),
          });
});

async function pair(): Promise<void> {
    const next = props.swiss.round + 1;

    if (
        !(await ask({
            title: trans('Pair round :round?', { round: String(next) }),
            body: trans(
                'Round :round is drawn from the current standings and cannot be drawn again.',
                { round: String(next) },
            ),
            confirmLabel: trans('Pair the next round'),
            cancelLabel: trans('Cancel'),
        }))
    ) {
        return;
    }

    router.post(pairNextRound(props.stageId).url, {}, { preserveScroll: true });
}
</script>

<template>
    <section
        class="flex flex-wrap items-center gap-3 rounded-xl border border-border bg-surface-raised p-4"
        aria-labelledby="desk-swiss"
    >
        <h2 id="desk-swiss" class="text-lg font-medium text-text">
            {{ $t('Swiss rounds') }}
        </h2>
        <p class="text-sm text-text-muted">
            {{
                $t('Round :round of :total', {
                    round: String(props.swiss.round),
                    total: String(props.swiss.totalRounds),
                })
            }}
        </p>
        <Button
            v-if="props.canManage"
            size="sm"
            :disabled="!props.swiss.canPair"
            @click="pair"
        >
            {{ $t('Pair the next round') }}
        </Button>
        <p v-if="reason !== null" class="text-sm text-text-muted" role="status">
            {{ reason }}
        </p>
        <p v-if="lateEntry !== null" class="w-full text-sm text-text-muted">
            {{ lateEntry }}
        </p>
    </section>
</template>
