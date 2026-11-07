<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { formatDateTime } from '@/lib/datetime';
import {
    desk as competitionDesk,
    entrants as competitionEntrants,
} from '@/routes/admin/competitions';

/**
 * The context at the top of the desk's check-in list: the competition's
 * check-in mode, what it means for captains and the links to the desk.
 * The mode is context, never a condition on the desk's buttons (§6).
 */
defineProps<{
    competition: {
        id: string;
        checkInMode: string;
        checkInModeLabel: string;
        requiresEventCheckIn: boolean;
        checkInOpensMinutesBefore: number;
        selfServiceOpensAt: string | null;
        selfServiceIsOpen: boolean;
    };
}>();
</script>

<template>
    <section
        class="flex flex-col gap-2 rounded-xl border border-border bg-surface-raised p-4 text-sm"
    >
        <p class="text-text">
            {{ $t('Mode:') }}
            <strong>{{ competition.checkInModeLabel }}</strong>
            <template v-if="competition.requiresEventCheckIn">
                {{
                    $t(
                        '— every roster member must have been scanned at the event door.',
                    )
                }}
            </template>
        </p>

        <p
            v-if="competition.checkInMode === 'self_service'"
            class="text-text-muted"
        >
            <template v-if="competition.selfServiceOpensAt">
                {{
                    $t(
                        'Captains may check in from :time (:minutes minutes before the start) until the competition starts.',
                        {
                            time: formatDateTime(
                                competition.selfServiceOpensAt,
                            ),
                            minutes: String(
                                competition.checkInOpensMinutesBefore,
                            ),
                        },
                    )
                }}
                {{
                    competition.selfServiceIsOpen
                        ? $t('The window is open now.')
                        : $t('It is not open yet.')
                }}
            </template>
            <template v-else>
                {{
                    $t(
                        'This competition has no start time, so the self-service window never opens. Set one on the competition, or check the teams in here.',
                    )
                }}
            </template>
        </p>

        <p
            v-else-if="competition.checkInMode === 'none'"
            class="text-text-muted"
        >
            {{
                $t(
                    'This competition does not require a check-in: every entered team counts as ready. You may still tick teams off here.',
                )
            }}
        </p>

        <p v-else class="text-text-muted">
            {{ $t('Only this desk checks teams in.') }}
        </p>

        <p class="flex flex-wrap gap-4">
            <Link
                :href="competitionDesk(competition.id).url"
                class="underline underline-offset-4 hover:text-accent"
            >
                {{ $t('Tournament desk') }}
            </Link>
            <Link
                :href="competitionEntrants(competition.id).url"
                class="underline underline-offset-4 hover:text-accent"
            >
                {{ $t('Entrants and rosters') }}
            </Link>
        </p>
    </section>
</template>
