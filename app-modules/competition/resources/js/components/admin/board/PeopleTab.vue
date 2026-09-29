<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';

/** The People tab (board design §7.4): who is here, where they are now, what waits on them. */
const props = defineProps<{
    people: Konventix.Competition.Data.BoardStagePersonData[];
}>();

function whereabouts(
    person: Konventix.Competition.Data.BoardStagePersonData,
): string {
    if (person.whereabouts === 'live') {
        return trans('Live in :competition', {
            competition: person.whereCompetitionName ?? '—',
        });
    }

    if (person.whereabouts === 'due') {
        return trans('Due in :competition', {
            competition: person.whereCompetitionName ?? '—',
        });
    }

    return trans('Free');
}
</script>

<template>
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-text-muted">
                <th scope="col">{{ $t('Person') }}</th>
                <th scope="col">{{ $t('Team') }}</th>
                <th scope="col">{{ $t('Whereabouts') }}</th>
                <th scope="col">{{ $t('Matches held up here') }}</th>
            </tr>
        </thead>
        <tbody>
            <tr
                v-for="person in props.people"
                :key="`${person.entrantId}-${person.userId}`"
                class="border-t border-border"
            >
                <td>{{ person.name }}</td>
                <td>{{ person.teamName }}</td>
                <td
                    :class="
                        person.whereabouts === 'free'
                            ? 'text-text-muted'
                            : 'text-warning'
                    "
                >
                    {{ whereabouts(person) }}
                </td>
                <td>{{ person.holdsUp }}</td>
            </tr>
        </tbody>
    </table>
</template>
