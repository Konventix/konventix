/**
 * D-CMP-42: the console suggests the event's start as the signup close. There
 * is no `signup_mode`; the window says it, and a competition that nobody
 * entered a close for would take entries until somebody remembers to close it
 * by hand. Both helpers speak the wall clock the `datetime-local` control
 * speaks (`YYYY-MM-DDTHH:MM`), as `toLocalDateTimeInput()` puts it.
 */

/**
 * Whether the suggestion is worth showing: there is one, and the field does
 * not already hold it.
 */
export function offerSignupClose(
    current: string,
    suggestion: string | null,
): boolean {
    return suggestion !== null && suggestion !== '' && current !== suggestion;
}

/**
 * What picking an event may fill in by itself on the create form: the
 * suggestion, but only into an empty field the organizer has not touched,
 * and never over something they typed or cleared on purpose.
 */
export function prefillSignupClose(
    current: string,
    edited: boolean,
    suggestion: string | null,
): string | null {
    return !edited && current === '' && suggestion ? suggestion : null;
}
