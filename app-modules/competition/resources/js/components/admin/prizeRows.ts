/**
 * The Prizes section's form rows (competition sponsors and prizes design
 * §4). Pure: the panel keeps the rows in `useForm` and moves, adds and
 * serialises them through these.
 */
export type PrizeFormRow = {
    /** Stable `v-for` key: the stored id, or a fresh one for a new row. */
    key: string;
    placement: string;
    prize: string;
    description: string;
    imageMediaId: string | null;
    sponsorId: string | null;
};

export type PrizePayloadRow = {
    placement: string;
    prize: string;
    description: string | null;
    imageMediaId: string | null;
    sponsorId: string | null;
};

let counter = 0;

export function rowsOf(
    prizes: Konventix.Competition.Data.PrizeRowData[],
): PrizeFormRow[] {
    return prizes.map((prize) => ({
        key: prize.id,
        placement: prize.placement,
        prize: prize.prize,
        description: prize.description ?? '',
        imageMediaId: prize.imageMediaId,
        sponsorId: prize.sponsorId,
    }));
}

export function blankRow(): PrizeFormRow {
    counter += 1;

    return {
        key: `new-prize-${counter}`,
        placement: '',
        prize: '',
        description: '',
        imageMediaId: null,
        sponsorId: null,
    };
}

/** Swaps the row with its neighbour; a move off either end changes nothing. */
export function moveRow(
    rows: readonly PrizeFormRow[],
    index: number,
    delta: -1 | 1,
): PrizeFormRow[] {
    const next = [...rows];
    const target = index + delta;

    if (
        index < 0 ||
        index >= rows.length ||
        target < 0 ||
        target >= rows.length
    ) {
        return next;
    }

    [next[index], next[target]] = [next[target], next[index]];

    return next;
}

export function payloadOf(rows: readonly PrizeFormRow[]): PrizePayloadRow[] {
    return rows.map((row) => {
        const description = row.description.trim();

        return {
            placement: row.placement.trim(),
            prize: row.prize.trim(),
            description: description === '' ? null : description,
            imageMediaId: row.imageMediaId,
            sponsorId: row.sponsorId,
        };
    });
}
