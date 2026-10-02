<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeader,
    TableNumber,
    TableRow,
} from '@/components/ui/table';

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
    <Table>
        <TableHeader>
            <TableRow class="hover:bg-transparent">
                <TableHead>{{ $t('Person') }}</TableHead>
                <TableHead>{{ $t('Team') }}</TableHead>
                <TableHead>{{ $t('Whereabouts') }}</TableHead>
                <TableHead>{{ $t('Matches held up here') }}</TableHead>
            </TableRow>
        </TableHeader>
        <TableBody>
            <TableEmpty
                v-if="props.people.length === 0"
                :colspan="4"
                :message="$t('No people here yet.')"
            />
            <TableRow
                v-for="person in props.people"
                :key="`${person.entrantId}-${person.userId}`"
            >
                <TableCell class="font-medium">{{ person.name }}</TableCell>
                <TableCell>{{ person.teamName }}</TableCell>
                <TableCell
                    :class="
                        person.whereabouts === 'free'
                            ? 'text-text-muted'
                            : 'text-warning'
                    "
                >
                    {{ whereabouts(person) }}
                </TableCell>
                <TableCell><TableNumber :value="person.holdsUp" /></TableCell>
            </TableRow>
        </TableBody>
    </Table>
</template>
