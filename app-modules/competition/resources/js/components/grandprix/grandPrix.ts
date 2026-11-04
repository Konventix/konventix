import { trans } from 'laravel-vue-i18n';

/**
 * Reading a Grand Prix stage for the pages (D-CMP-52..55, ADR-0097): the
 * lobby letters, a race's finishing order from its slot scores, and the
 * table per lobby. Pure functions, so the pages and their tests share one
 * reading; the server's `RaceResult` and `GrandPrixAdvancement` are the
 * source of truth and these only mirror what is printed.
 */
type Side = Konventix.Competition.Data.BracketSideData;
type Standing = Konventix.Competition.Data.DeskStandingData;
type Detail = Konventix.Competition.Data.GrandPrixDetailData;

/** A, B … Z, AA: the lobby of a match position (`GrandPrixGenerator::lobbyLabel`). */
export function lobbyLetter(position: number): string {
    let label = '';

    for (let n = position; n > 0; n = Math.floor((n - 1) / 26)) {
        label = String.fromCharCode(65 + ((n - 1) % 26)) + label;
    }

    return label;
}

export type FinishRow = {
    position: number;
    teamName: string | null;
    teamId: string | null;
    /** The place, or null for a driver without a result. */
    place: number | null;
    score: number | null;
    points: number | null;
};

/**
 * A race as its finishing order: placement scores ascending, cup points
 * descending, drivers without a score behind everybody. Equal scores share
 * a place ("1224").
 */
export function finishingOrder(
    sides: Side[],
    grandPrix: Pick<Detail, 'resultUnit' | 'pointsTable'>,
): FinishRow[] {
    const placement = grandPrix.resultUnit === 'placement';
    const filled = sides.filter((side) => side.entrantId !== null);
    const scored = filled
        .filter((side) => side.score !== null)
        .sort((a, b) =>
            placement ? a.score! - b.score! : b.score! - a.score!,
        );
    const unscored = filled.filter((side) => side.score === null);

    const rows: FinishRow[] = [];
    let place = 0;

    scored.forEach((side, index) => {
        if (index === 0 || side.score !== scored[index - 1].score) {
            place = index + 1;
        }

        rows.push({
            position: side.position,
            teamName: side.teamName,
            teamId: side.teamId,
            place,
            score: side.score,
            points: placement
                ? (grandPrix.pointsTable[place - 1] ?? 0)
                : side.score,
        });
    });

    for (const side of unscored) {
        rows.push({
            position: side.position,
            teamName: side.teamName,
            teamId: side.teamId,
            place: null,
            score: null,
            points: null,
        });
    }

    return rows;
}

export type LobbyTable = {
    lobby: string;
    rows: (Standing & { lobbyPlace: number })[];
};

/**
 * The table of every lobby of a fixed stage, best first. A driver's lobby
 * place counts the lobby-mates strictly ahead of them, so level drivers
 * share it.
 */
export function lobbyTables(standings: Standing[]): LobbyTable[] {
    const lobbies = new Map<string, Standing[]>();

    for (const row of standings) {
        if (row.group === null) {
            continue;
        }

        lobbies.set(row.group, [...(lobbies.get(row.group) ?? []), row]);
    }

    return [...lobbies.entries()]
        .sort(([a], [b]) => a.length - b.length || a.localeCompare(b))
        .map(([lobby, rows]) => ({
            lobby,
            rows: rows
                .sort((a, b) => (a.placement ?? 1e9) - (b.placement ?? 1e9))
                .map((row) => ({
                    ...row,
                    lobbyPlace:
                        1 +
                        rows.filter(
                            (other) =>
                                (other.placement ?? 1e9) <
                                (row.placement ?? 1e9),
                        ).length,
                })),
        }));
}

/** The mark a table prints beside a driver at the cut (D-CMP-55). */
export function advanceLabel(advance: string | null): string | null {
    return (
        {
            advances: trans('Advances'),
            filler: trans('Advances (fill-up)'),
            tie: trans('Tie at the cut'),
        }[advance ?? ''] ?? null
    );
}

/** Ordinal-free place text: "1" … or an en dash for no result. */
export function placeText(place: number | null): string {
    return place === null ? '–' : String(place);
}
