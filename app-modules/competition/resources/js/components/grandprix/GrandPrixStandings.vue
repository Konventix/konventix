<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import { decideTie } from '@/routes/admin/competition-stages';
import { advanceLabel, lobbyTables } from './grandPrix';

/**
 * A Grand Prix stage's table, overall and per lobby (D-CMP-52, D-CMP-55,
 * ADR-0097). The same component serves the public page and the desk.
 *
 * Marks at the cut come from the server (`GrandPrixAdvancement`): who
 * advances, who comes in as a fill-up, and who is level across the cut. Level
 * drivers are never ordered here. The desk (`stageId` set, `canDecide`) gets
 * a small form per tie to rule on their order, which is the organizers'
 * decision and nobody else's.
 */
type Standing = Konventix.Competition.Data.DeskStandingData;

const props = defineProps<{
    standings: Standing[];
    grandPrix: Konventix.Competition.Data.GrandPrixDetailData;
    /** Set on the desk only: the stage the tie ruling is posted to. */
    stageId?: string;
    canDecide?: boolean;
    /**
     * The "Advances" column. The public page turns it off for a competition
     * with a single stage (#799): nobody advances anywhere, so the marks
     * would hint at a stage that does not exist. The desk keeps it.
     */
    showAdvance?: boolean;
}>();

const advanceShown = computed(() => props.showAdvance !== false);

const fixed = computed(() => props.grandPrix.lobbyMode === 'fixed');
const lobbies = computed(() =>
    fixed.value ? lobbyTables(props.standings) : [],
);

/** The drivers level across a cut, grouped by the placement they share. */
const ties = computed(() => {
    const byPlacement = new Map<number, Standing[]>();

    for (const row of props.standings) {
        if (row.advance === 'tie' && row.placement !== null) {
            byPlacement.set(row.placement, [
                ...(byPlacement.get(row.placement) ?? []),
                row,
            ]);
        }
    }

    return [...byPlacement.values()];
});

const rulings = ref<Record<number, string[]>>({});
const error = ref<string | undefined>();

function ruling(tie: Standing[]): string[] {
    return rulings.value[tie[0].placement!] ?? tie.map((row) => row.entrantId);
}

function move(tie: Standing[], index: number, by: number): void {
    const order = [...ruling(tie)];
    const target = index + by;

    if (target < 0 || target >= order.length) {
        return;
    }

    [order[index], order[target]] = [order[target], order[index]];
    rulings.value = { ...rulings.value, [tie[0].placement!]: order };
}

function nameOf(entrantId: string): string {
    return (
        props.standings.find((row) => row.entrantId === entrantId)?.teamName ??
        '—'
    );
}

function save(tie: Standing[]): void {
    error.value = undefined;

    router.post(
        decideTie(props.stageId!).url,
        { order: ruling(tie) },
        {
            preserveScroll: true,
            onError: (errors) => (error.value = errors.order ?? errors.desk),
        },
    );
}
</script>

<template>
    <section class="flex flex-col gap-4" aria-labelledby="gp-standings">
        <h2 id="gp-standings" class="text-lg font-medium text-text">
            {{ $t('Standings') }}
        </h2>

        <Table>
            <TableHeader>
                <TableRow class="hover:bg-transparent">
                    <TableHead>#</TableHead>
                    <TableHead>{{ $t('Driver') }}</TableHead>
                    <TableHead v-if="fixed">{{ $t('Lobby') }}</TableHead>
                    <TableHead>
                        <abbr :title="$t('Race wins')">{{ $t('W') }}</abbr>
                    </TableHead>
                    <TableHead>{{ $t('Points') }}</TableHead>
                    <TableHead v-if="advanceShown">
                        <span class="sr-only">{{ $t('Advancing') }}</span>
                    </TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                <TableEmpty
                    v-if="props.standings.length === 0"
                    :colspan="(fixed ? 5 : 4) + (advanceShown ? 1 : 0)"
                    :message="$t('No standings yet.')"
                />
                <TableRow
                    v-for="row in props.standings"
                    :key="row.entrantId"
                    :data-advance="row.advance ?? undefined"
                >
                    <TableCell
                        ><TableNumber :value="row.placement"
                    /></TableCell>
                    <TableCell>{{ row.teamName }}</TableCell>
                    <TableCell v-if="fixed">{{ row.group ?? '' }}</TableCell>
                    <TableCell><TableNumber :value="row.wins" /></TableCell>
                    <TableCell><TableNumber :value="row.points" /></TableCell>
                    <TableCell v-if="advanceShown">
                        <Badge
                            v-if="advanceLabel(row.advance)"
                            :variant="
                                row.advance === 'tie'
                                    ? 'destructive'
                                    : 'outline'
                            "
                        >
                            {{ advanceLabel(row.advance) }}
                        </Badge>
                    </TableCell>
                </TableRow>
            </TableBody>
        </Table>

        <form
            v-for="tie in props.canDecide && props.stageId ? ties : []"
            :key="tie[0].placement ?? 0"
            class="flex flex-col gap-2 rounded-surfaces edge-surfaces border-border p-3"
            @submit.prevent="save(tie)"
        >
            <p class="text-sm text-text">
                {{
                    $t(
                        'These drivers are level in every tiebreaker, and the cut for the next stage runs through them. Put them in the order you decide.',
                    )
                }}
            </p>
            <ol class="flex flex-col gap-1">
                <li
                    v-for="(entrantId, index) in ruling(tie)"
                    :key="entrantId"
                    class="flex items-center gap-2 text-sm"
                >
                    <span class="w-5 text-text-muted">{{ index + 1 }}.</span>
                    <span class="grow">{{ nameOf(entrantId) }}</span>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        :disabled="index === 0"
                        :aria-label="$t('Move up')"
                        @click="move(tie, index, -1)"
                    >
                        {{ '↑' }}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        :disabled="index === ruling(tie).length - 1"
                        :aria-label="$t('Move down')"
                        @click="move(tie, index, 1)"
                    >
                        {{ '↓' }}
                    </Button>
                </li>
            </ol>
            <div>
                <Button type="submit" size="sm">{{
                    $t('Decide this order')
                }}</Button>
            </div>
        </form>
        <InputError :message="error" role="alert" />

        <template v-if="fixed && lobbies.length > 1">
            <details
                v-for="table in lobbies"
                :key="table.lobby"
                class="rounded-surfaces edge-surfaces border-border p-3"
            >
                <summary class="cursor-pointer text-sm font-medium text-text">
                    {{ $t('Lobby :name', { name: table.lobby }) }}
                </summary>
                <Table class="mt-2">
                    <TableHeader>
                        <TableRow class="hover:bg-transparent">
                            <TableHead>#</TableHead>
                            <TableHead>{{ $t('Driver') }}</TableHead>
                            <TableHead>{{ $t('Points') }}</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow
                            v-for="row in table.rows"
                            :key="row.entrantId"
                        >
                            <TableCell>
                                <TableNumber :value="row.lobbyPlace" />
                            </TableCell>
                            <TableCell>{{ row.teamName }}</TableCell>
                            <TableCell
                                ><TableNumber :value="row.points"
                            /></TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </details>
        </template>
    </section>
</template>
