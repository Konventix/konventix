/**
 * The rules of the "Add an entry" control (#680) that the server also holds:
 * the desk adds while a competition is published or its signup is closed
 * (`AddEntrant`), and a team of more than one needs a name the organizer types
 * because a captain's own form asks for one. A solo entry may leave it empty
 * and is named after the person's handle. The server decides; this only
 * keeps the control from offering what it will refuse.
 */
const ENTRY_STATUSES = ['published', 'signup_closed'];

/** Whether the control is offered for a competition in this state. */
export function mayAddEntry(status: string): boolean {
    return ENTRY_STATUSES.includes(status);
}

/** Whether "Add" can be pressed: a team contest needs the typed name. */
export function entryIsComplete(teamSize: number, name: string): boolean {
    return teamSize <= 1 || name.trim() !== '';
}
