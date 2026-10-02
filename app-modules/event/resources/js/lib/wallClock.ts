/**
 * The two halves of an ADR-0027 wall clock, `Y-m-d H:i:s`.
 *
 * Joined back exactly as it came apart, seconds included: `UpdateEventDetails`
 * decides whether an event was *rescheduled* by comparing the stored
 * `Y-m-d H:i:s` against what arrives, so normalising the seconds away would
 * announce a reschedule to everyone holding a registration every time somebody
 * saved the description.
 */
export function wallClockParts(value: string): [string, string, string] {
    const parts = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::(\d{2}))?$/.exec(
        value,
    );

    return parts === null
        ? ['', '', '00']
        : [parts[1], parts[2], parts[3] ?? '00'];
}

export function joinWallClock(
    value: string,
    date: string,
    time: string,
): string {
    const [, , seconds] = wallClockParts(value);

    return date === ''
        ? ''
        : `${date} ${time === '' ? '00:00' : time}:${seconds}`;
}
