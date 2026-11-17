<script setup lang="ts">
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

/**
 * The stage's table (design §9 "the bracket or table"): placements as
 * `CalculateStandings` last wrote them. A leaderboard ranks on its aggregate
 * score, which travels as `tiebreaker` (§7.2); every other format on its
 * record. Grouped stages show their group.
 */
const props = defineProps<{
    standings: Konventix.Competition.Data.DeskStandingData[];
    /** The leaderboard's unit, or null for a format that plays matches. */
    unit: string | null;
}>();
</script>

<template>
    <section class="flex flex-col gap-3" aria-labelledby="desk-standings">
        <h2 id="desk-standings" class="text-lg font-medium text-text">
            {{ $t('Standings') }}
        </h2>

        <Table>
            <TableHeader>
                <TableRow class="hover:bg-transparent">
                    <TableHead>#</TableHead>
                    <TableHead>{{ $t('Team') }}</TableHead>
                    <template v-if="props.unit !== null">
                        <TableHead>{{ $t('Score') }}</TableHead>
                    </template>
                    <template v-else>
                        <TableHead>{{ $t('Group') }}</TableHead>
                        <TableHead>
                            <abbr :title="$t('Wins')">{{ $t('W') }}</abbr>
                        </TableHead>
                        <TableHead>
                            <abbr :title="$t('Losses')">{{ $t('L') }}</abbr>
                        </TableHead>
                        <TableHead>
                            <abbr :title="$t('Draws')">{{ $t('D') }}</abbr>
                        </TableHead>
                        <TableHead>{{ $t('Points') }}</TableHead>
                    </template>
                </TableRow>
            </TableHeader>
            <TableBody>
                <TableEmpty
                    v-if="props.standings.length === 0"
                    :colspan="props.unit !== null ? 3 : 7"
                    :message="$t('No standings yet.')"
                />
                <TableRow v-for="row in props.standings" :key="row.entrantId">
                    <TableCell
                        ><TableNumber :value="row.placement"
                    /></TableCell>
                    <TableCell>
                        {{ row.teamName }}
                        <span
                            v-if="row.joinedRound !== null"
                            class="ml-1 text-xs text-text-muted"
                        >
                            {{
                                $t('Late entry, from round :round', {
                                    round: String(row.joinedRound),
                                })
                            }}
                        </span>
                    </TableCell>
                    <template v-if="props.unit !== null">
                        <TableCell>
                            {{
                                row.tiebreaker === null
                                    ? '—'
                                    : `${row.tiebreaker} ${props.unit}`
                            }}
                        </TableCell>
                    </template>
                    <template v-else>
                        <TableCell>{{ row.group ?? '' }}</TableCell>
                        <TableCell><TableNumber :value="row.wins" /></TableCell>
                        <TableCell
                            ><TableNumber :value="row.losses"
                        /></TableCell>
                        <TableCell
                            ><TableNumber :value="row.draws"
                        /></TableCell>
                        <TableCell
                            ><TableNumber
                                :value="row.score ?? row.points"
                                format="decimal"
                        /></TableCell>
                    </template>
                </TableRow>
            </TableBody>
        </Table>
    </section>
</template>
