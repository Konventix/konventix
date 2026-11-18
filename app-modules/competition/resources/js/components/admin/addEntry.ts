/**
 * The rules of the "Add an entry" control (#680) that the server also holds:
 * the desk adds while a competition is published or its signup is closed
 * (`AddEntrant`) and, for a Swiss stage with late entry, while it runs, and a team of more than one needs a name the organizer types
 * because a captain's own form asks for one. A solo entry may leave it empty
 * and is named after the person's handle. The server decides; this only
 * keeps the control from offering what it will refuse.
 */
const ENTRY_STATUSES = ['published', 'signup_closed'];

/**
 * Whether the control is offered for a competition in this state. A running
 * competition offers it only while a Swiss stage still takes a late entry
 * (#793): the server says so, this follows. A signup-closed competition whose
 * Swiss stage is drawn is the same (#797): the server's `lateEntryReason` says
 * why it refuses, and then the page shows the reason instead of the control.
 */
export function mayAddEntry(
    status: string,
    lateEntryOpen = false,
    lateEntryReason: string | null = null,
): boolean {
    if (status === 'running') {
        return lateEntryOpen;
    }

    return (
        ENTRY_STATUSES.includes(status) &&
        !(status === 'signup_closed' && lateEntryReason !== null)
    );
}

/** Whether "Add" can be pressed: a team contest needs the typed name. */
export function entryIsComplete(teamSize: number, name: string): boolean {
    return teamSize <= 1 || name.trim() !== '';
}
