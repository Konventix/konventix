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

/** Case and accents do not count: the key two spellings of one name share. */
export function normalise(text: string): string {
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

/** How many typed names a device keeps (#671). */
export const SAVED_NAMES_MAX = 20;

/**
 * The names typed under "Someone else" that the device remembers (#671), the
 * latest use first: plain labels, never a user id, so a picked one becomes a
 * free-text tag exactly like a typed one. Personal data, kept on the device
 * only (ADR-0033 amendment) and wiped with everything else.
 */
export function rememberName(
    names: readonly string[],
    input: string,
): string[] {
    const tag = freeTextTag(input);

    if (tag === null) {
        return [...names];
    }

    const key = normalise(tag.label);

    // The latest spelling wins: the older entry goes, the new one leads.
    return [
        tag.label,
        ...names.filter((name) => normalise(name) !== key),
    ].slice(0, SAVED_NAMES_MAX);
}

export function forgetName(names: readonly string[], label: string): string[] {
    const key = normalise(label);

    return names.filter((name) => normalise(name) !== key);
}

/**
 * A stored list is read back from IndexedDB: keep what is a well-formed
 * label (as `isValidTag` judges a free-text tag), drop the rest, de-duplicate
 * and cap, so a tampered or foreign value cannot grow the sheet.
 */
export function sanitiseSavedNames(value: unknown): string[] {
    if (!Array.isArray(value)) {
        return [];
    }

    const seen = new Set<string>();
    const names: string[] = [];

    for (const item of value) {
        if (
            typeof item !== 'string' ||
            !isValidTag({ user_id: null, label: item })
        ) {
            continue;
        }

        const label = item.trim();
        const key = normalise(label);

        if (seen.has(key)) {
            continue;
        }

        seen.add(key);
        names.push(label);

        if (names.length === SAVED_NAMES_MAX) {
            break;
        }
    }

    return names;
}

/** The saved names that match the filter, in their order (same rule as the crew filter). */
export function filterNames(names: readonly string[], query: string): string[] {
    return filterCrew(
        names.map((name) => ({ user_id: name, display_name: name })),
        query,
    ).map((member) => member.display_name);
}
