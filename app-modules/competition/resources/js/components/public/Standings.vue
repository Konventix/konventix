<script setup lang="ts">
import { computed } from 'vue';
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
import { formatScore } from './scoreValue';

/**
 * The stage's table on the public page (design §10): placements as
 * `CalculateStandings` last wrote them. A leaderboard ranks on its aggregate
 * score, which travels as `tiebreaker` (§7.2); every other format on its
 * record. Grouped stages show their group.
 */
const props = defineProps<{
    standings: Konventix.Competition.Data.DeskStandingData[];
    /** The leaderboard's unit, or null for a format that plays matches. */
    unit: string | null;
    /** The leaderboard's decimal places (§7.2). */
    decimals?: number | null;
}>();

const grouped = computed(() =>
    props.standings.some((row) => row.group !== null),
);
</script>

<template>
    <Table>
        <TableHeader>
            <TableRow class="hover:bg-transparent">
                <TableHead>{{ $t('Place') }}</TableHead>
                <TableHead>{{ $t('Team') }}</TableHead>
                <TableHead v-if="props.unit !== null">
                    {{ $t('Score') }}
                </TableHead>
                <template v-else>
                    <TableHead v-if="grouped">{{ $t('Group') }}</TableHead>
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
                :colspan="props.unit !== null ? 3 : grouped ? 7 : 6"
                :message="$t('No standings yet.')"
            />
            <TableRow v-for="row in props.standings" :key="row.entrantId">
                <TableCell><TableNumber :value="row.placement" /></TableCell>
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
                <TableCell v-if="props.unit !== null">
                    {{
                        formatScore(
                            row.tiebreaker,
                            props.unit,
                            props.decimals ?? null,
                        )
                    }}
                </TableCell>
                <template v-else>
                    <TableCell v-if="grouped">
                        {{ row.group?.replace(/^group-/, '').toUpperCase() }}
                    </TableCell>
                    <TableCell><TableNumber :value="row.wins" /></TableCell>
                    <TableCell><TableNumber :value="row.losses" /></TableCell>
                    <TableCell><TableNumber :value="row.draws" /></TableCell>
                    <TableCell
                        ><TableNumber
                            :value="row.score ?? row.points"
                            format="decimal"
                    /></TableCell>
                </template>
            </TableRow>
        </TableBody>
    </Table>
</template>
