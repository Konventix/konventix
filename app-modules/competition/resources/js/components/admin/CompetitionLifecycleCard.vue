<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useConfirm } from '@/composables/useConfirm';
import { formatDateTime } from '@/lib/datetime';
import { transition as transitionCompetition } from '@/routes/admin/competitions';

/**
 * The lifecycle an organizer drives a competition through (design §4): each
 * button posts the state it moves to, and `CompetitionStatus`'s transition
 * table decides whether that move exists at all. Starting additionally needs
 * a drawn bracket and no incomplete roster; the server says which one it was.
 */
const props = defineProps<{
    competitionId: string;
    entrants: number;
    publishedAt: string | null;
    stageGenerated: boolean;
    transitions: { status: string; label: string }[];
}>();

/**
 * The lifecycle posts on its own rather than through `form`, so its refusal
 * ("you cannot start from here", "no bracket drawn yet") arrives outside the
 * form's error bag and is held here for the message below the buttons.
 */
const transitionError = ref<string | undefined>(undefined);

/**
 * The two moves nothing comes back from — `Cancelled` and `Finished` are
 * terminal (`CompetitionStatus::isTerminal()`) — ask first, and cancelling is
 * styled as the destructive act it is (final review, part 3, I2).
 */
const ask = useConfirm();

function terminalQuestions(): Record<
    string,
    { title: string; description: string }
> {
    return {
        cancelled: {
            title: trans('Cancel this competition?'),
            description: trans(
                'It will not be played. The public page stays up, marked as cancelled, and nothing moves from here: it cannot be reopened.',
            ),
        },
        finished: {
            title: trans('Finish this competition?'),
            description: trans(
                'The standings become final and nothing moves from here. Open matches stay unplayed.',
            ),
        },
    };
}

async function choose(option: {
    status: string;
    label: string;
}): Promise<void> {
    const question = terminalQuestions()[option.status];

    if (question === undefined) {
        move(option.status);

        return;
    }

    if (
        !(await ask({
            title: question.title,
            body: question.description,
            confirmLabel: option.label,
            cancelLabel: trans('Keep it'),
            destructive: option.status === 'cancelled',
        }))
    ) {
        return;
    }

    move(option.status);
}

function move(status: string): void {
    transitionError.value = undefined;

    router.post(
        transitionCompetition(props.competitionId).url,
        { status },
        {
            preserveScroll: true,
            onError: (errors) => {
                transitionError.value = errors.status;
            },
        },
    );
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Lifecycle') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-3">
            <p class="text-sm text-text-muted">
                {{
                    $tChoice(
                        '{1} :count entrant, incomplete rosters included.|[0,*] :count entrants, incomplete rosters included.',
                        props.entrants,
                    )
                }}
                <template v-if="props.publishedAt">
                    {{
                        $t('Published :time.', {
                            time: formatDateTime(props.publishedAt),
                        })
                    }}
                </template>
                <template v-if="!props.stageGenerated">
                    {{
                        $t(
                            'The bracket has not been drawn yet, so it cannot start.',
                        )
                    }}
                </template>
            </p>
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    v-for="option in props.transitions"
                    :key="option.status"
                    type="button"
                    :variant="
                        option.status === 'cancelled'
                            ? 'destructive'
                            : 'outline'
                    "
                    size="sm"
                    @click="choose(option)"
                >
                    {{ option.label }}
                </Button>
                <span
                    v-if="props.transitions.length === 0"
                    class="text-sm text-text-muted"
                >
                    {{
                        $t(
                            'This competition is history — nothing moves from here.',
                        )
                    }}
                </span>
            </div>
            <InputError :message="transitionError" role="alert" />
        </CardContent>
    </Card>
</template>
