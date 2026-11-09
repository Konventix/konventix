import { t } from './i18n';

/**
 * What the guest gets at the door after the scan (#759, D-BDG-24): a label or
 * not, and the A6 from the entrance printer, from the prepared stack, printed
 * by the guest, or none. Resolved by the server per ticket type and for crew
 * and sent with the feed as `badge_handouts`; the device only looks it up.
 * No personal data, as everywhere at the door (ADR-0033).
 */
export type Handout = {
    label: boolean;
    a6: 'printer' | 'batch' | 'download' | 'none';
};

export type BadgeHandouts = {
    types: Array<Handout & { id: string; name: string }>;
    crew: Handout;
    /** A ticket whose type the table does not list (sold after the table was written). */
    default: Handout;
};

function same(a: Handout, b: Handout): boolean {
    return a.label === b.label && a.a6 === b.a6;
}

/**
 * The handout for a ticket, or null when the device cannot tell. A scan carries
 * ids only (the token and the feed hold no ticket type), so a crew ticket is
 * known from the feed's crew list, and any other ticket gets the answer when
 * the whole table agrees for every type. A check-in by name knows the type's
 * name and looks it up. Where the table differs by type and the type is not
 * known, nothing is shown rather than a guess.
 */
export function resolveHandout(
    table: BadgeHandouts | null | undefined,
    ticket: { crew: boolean; typeName: string | null },
): Handout | null {
    if (table === null || table === undefined) {
        return null;
    }

    if (ticket.crew) {
        return table.crew;
    }

    if (ticket.typeName !== null) {
        const wanted = ticket.typeName.trim().toLowerCase();
        const found = table.types.find(
            (type) => type.name.trim().toLowerCase() === wanted,
        );

        if (found !== undefined) {
            return found;
        }
    }

    const all = [table.default, ...table.types];

    return all.every((each) => same(each, table.default))
        ? table.default
        : null;
}

/** The staff's sentence for a handout: what to give the guest now. */
export function handoutWords(handout: Handout | null): string | null {
    if (handout === null) {
        return null;
    }

    if (handout.label) {
        switch (handout.a6) {
            case 'printer':
                return t('A6 from the printer + label');
            case 'batch':
                return t('A6 from the stack + label');
            case 'download':
                return t('A6 printed by the guest + label');
            default:
                return t('Label only');
        }
    }

    switch (handout.a6) {
        case 'printer':
            return t('A6 from the printer');
        case 'batch':
            return t('A6 from the stack');
        case 'download':
            return t('A6 printed by the guest');
        default:
            return t('Nothing to hand out');
    }
}
