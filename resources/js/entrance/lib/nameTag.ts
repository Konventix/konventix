import { OPERATOR_LABEL_MAX, cappedLabel } from './queue';
import type { OperatorTag } from './sync';

/**
 * The name tag (spec §6.2, D-ENT-02): who operates this device, for audit
 * only. It is not a login. A tag is either a crew member from the delta's
 * `crew` list — uploaded as the user id alone, so no name leaves the device
 * with a scan — or free text of at most 60 characters for somebody not on the
 * list. The server keeps a user id only for crew of the event.
 */
export type CrewMember = { user_id: string; display_name: string };

export type NameTag = { user_id: string | null; label: string };

/** One cap for free text: the queue's, which mirrors the server's `mb_substr`. */
export const LABEL_MAX = OPERATOR_LABEL_MAX;

export function crewTag(member: CrewMember): NameTag {
    return { user_id: member.user_id, label: member.display_name };
}

/** Counts code points, as the server's `mb_substr` does, so an emoji is one. */
export function freeTextTag(input: string): NameTag | null {
    const label = cappedLabel(input.replace(/\s+/g, ' '));

    return label === undefined ? null : { user_id: null, label };
}

function normalise(text: string): string {
    return text
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();
}

/**
 * Every word of the query must appear somewhere in the name; case and accents
 * do not matter. The order the server sent (by name) is kept.
 */
export function filterCrew(
    crew: readonly CrewMember[],
    query: string,
): CrewMember[] {
    const words = normalise(query)
        .split(/\s+/)
        .filter((word) => word !== '');

    if (words.length === 0) {
        return [...crew];
    }

    return crew.filter((member) => {
        const name = normalise(member.display_name);

        return words.every((word) => name.includes(word));
    });
}

/**
 * A crew tag whose member is no longer on the crew list (badge revoked). The
 * tag is kept — the operator decides whether to switch — never silently replaced.
 */
export function isStale(
    tag: NameTag | null,
    crew: readonly CrewMember[] | null,
): boolean {
    // `null`: the list is unknown (never synced, or an older server without
    // `crew`). Nothing can be said about the tag then, so it is not flagged.
    if (crew === null) {
        return false;
    }

    return (
        tag !== null &&
        tag.user_id !== null &&
        !crew.some((member) => member.user_id === tag.user_id)
    );
}

/** What rides on a scan (and, from Slice 4, on a search): one field, never both. */
export function operatorFields(tag: NameTag | null): OperatorTag {
    if (tag === null) {
        return {};
    }

    if (tag.user_id !== null) {
        return { operator_user_id: tag.user_id };
    }

    const label = cappedLabel(tag.label);

    return label === undefined ? {} : { operator_label: label };
}

export function withOperator<T extends object>(
    scan: T,
    tag: NameTag | null,
): T & OperatorTag {
    return { ...scan, ...operatorFields(tag) };
}

/** A stored tag is read back from IndexedDB: trust its shape, not its presence. */
export function isValidTag(value: unknown): value is NameTag {
    if (typeof value !== 'object' || value === null) {
        return false;
    }

    const { user_id: userId, label } = value as Record<string, unknown>;

    if (typeof label !== 'string' || label.trim() === '') {
        return false;
    }

    if (userId === null) {
        // Free text only is capped; a crew tag keeps the display name it was
        // picked with, however long, and is never dropped on reload.
        return Array.from(label).length <= LABEL_MAX;
    }

    return typeof userId === 'string' && userId !== '';
}
