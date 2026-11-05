import { trans, transChoice } from 'laravel-vue-i18n';
import { calendarDayInZone, formatEventDateTime } from '@/lib/datetime';

/**
 * What the lifecycle confirmation dialog says and asks for (#672). One plan
 * per transition, built from the event and the clock, so the dialog is a
 * dumb renderer and every rule here is testable without mounting it.
 *
 * The consequence sentences are the code's, not guesses: each one was read
 * off the Action and the listeners of the other modules that hear its
 * contract event (see the Event SPEC, "Event lifecycle"). In particular no
 * lifecycle transition sends a mail to anybody today, and the sentences say
 * so where it matters.
 */
export type TransitionEvent = {
    name: string;
    startsAt: string;
    endsAt: string;
    timezone: string;
};

export type TransitionPlan = {
    title: string;
    confirmLabel: string;
    consequences: string[];
    /** A warning that does not block (Start, well before the event). */
    warning: string | null;
    /** Conclude, Cancel and Archive: the event's name must be typed. */
    requireName: boolean;
    /** Cancel: the reason code the Action stores. */
    askReason: boolean;
    destructive: boolean;
};

const ONE_DAY_MS = 24 * 60 * 60 * 1000;

/**
 * "Ignore case and surrounding spaces" (operator decision 2): what has to
 * match is the name as the operator sees it, not a precise string.
 */
export function nameMatches(typed: string, name: string): boolean {
    const wanted = name.trim().toLowerCase();

    return wanted !== '' && typed.trim().toLowerCase() === wanted;
}

/**
 * Whole calendar days from today to the event's first day, both read on the
 * event's own clock, or null when the start is not more than a day away
 * (operator decision 3). A start 30 hours ahead can be one calendar day away
 * or two, which is why the day count comes from the dates and the "more than
 * a day" test from the instants.
 */
export function daysUntilStart(
    event: TransitionEvent,
    now: Date = new Date(),
): number | null {
    const start = new Date(event.startsAt);

    if (
        Number.isNaN(start.getTime()) ||
        start.getTime() - now.getTime() <= ONE_DAY_MS
    ) {
        return null;
    }

    const day = (iso: string): number => {
        const [year, month, date] = iso.split('-').map(Number);

        return Date.UTC(year, month - 1, date) / ONE_DAY_MS;
    };

    return Math.max(
        1,
        day(calendarDayInZone(event.startsAt, event.timezone)) -
            day(calendarDayInZone(now.toISOString(), event.timezone)),
    );
}

/** "SX31 starts on November 20, in 15 days." on the event's own clock. */
function farStartWarning(
    event: TransitionEvent,
    days: number,
    now: Date,
): string {
    const sameYear =
        calendarDayInZone(event.startsAt, event.timezone).slice(0, 4) ===
        calendarDayInZone(now.toISOString(), event.timezone).slice(0, 4);

    const date = formatEventDateTime(event.startsAt, event.timezone, {
        dateStyle: undefined,
        timeStyle: undefined,
        month: 'long',
        day: 'numeric',
        ...(sameYear ? {} : { year: 'numeric' }),
        zoneHint: false,
    });

    return trans(
        ':name starts on :date, :in. Start it now only if the doors really open early.',
        {
            name: event.name,
            date,
            in: transChoice('{1} in :count day|[2,*] in :count days', days, {
                count: String(days),
            }),
        },
    );
}

export function planTransition(
    transition: string,
    event: TransitionEvent,
    now: Date = new Date(),
): TransitionPlan {
    const name = event.name;
    const none = {
        warning: null,
        requireName: false,
        askReason: false,
        destructive: false,
    };

    switch (transition) {
        case 'announce':
            return {
                ...none,
                title: trans('Announce :name?', { name }),
                confirmLabel: trans('Announce'),
                consequences: [
                    trans(
                        'The event page opens, and the offers of a public event can be listed in the shop. The programme and tournament pages stay closed until you publish.',
                    ),
                    trans('No mail is sent.'),
                ],
            };
        case 'publish':
            return {
                ...none,
                title: trans('Publish :name?', { name }),
                confirmLabel: trans('Publish'),
                consequences: [
                    trans(
                        'The programme and tournament pages open to everyone, and a public event is listed on the event list.',
                    ),
                    trans('No mail is sent.'),
                ],
            };
        case 'unpublish':
            return {
                ...none,
                title: trans('Unpublish :name?', { name }),
                confirmLabel: trans('Unpublish'),
                consequences: [
                    trans(
                        'The event goes back to Announced: its programme and tournament pages close again. The event page and the shop offers stay up, and nothing already sold or registered changes.',
                    ),
                    trans('No mail is sent.'),
                ],
            };
        case 'start': {
            const days = daysUntilStart(event, now);

            return {
                ...none,
                title: trans('Start :name?', { name }),
                confirmLabel: trans('Start'),
                warning:
                    days === null ? null : farStartWarning(event, days, now),
                consequences: [
                    trans(
                        'The event is marked as running, and the programme, tournaments and staffing follow. No mail is sent.',
                    ),
                    trans(
                        'A start can be undone while the event is running; concluding it cannot.',
                    ),
                ],
            };
        }
        case 'undo-start':
            return {
                ...none,
                title: trans('Undo the start of :name?', { name }),
                confirmLabel: trans('Undo start'),
                consequences: [
                    trans(
                        'The event goes back to Published, and the programme, tournaments and staffing follow. Check-ins already recorded stay. No mail is sent.',
                    ),
                    trans('The undo is written to the audit log.'),
                ],
            };
        case 'conclude':
            return {
                ...none,
                title: trans('Conclude :name?', { name }),
                confirmLabel: trans('Conclude'),
                requireName: true,
                destructive: true,
                consequences: [
                    trans(
                        'Hub access ends for everybody, the event’s community rooms close, and the retention clocks start. Buyers and ticket holders can no longer change seats.',
                    ),
                    trans('This cannot be undone. No mail is sent.'),
                ],
            };
        case 'cancel':
            return {
                ...none,
                title: trans('Call off :name?', { name }),
                confirmLabel: trans('Cancel event'),
                requireName: true,
                askReason: true,
                destructive: true,
                consequences: [
                    trans(
                        'The event is marked as called off: hub access ends, the community rooms close, seat and pickup reminders stop, and the programme and tournament pages close.',
                    ),
                    trans(
                        'Orders, tickets and registrations stay as they are, nothing is refunded automatically, and no mail is sent: tell the attendees yourself.',
                    ),
                    trans('This cannot be undone.'),
                ],
            };
        case 'archive':
            return {
                ...none,
                title: trans('Archive :name?', { name }),
                confirmLabel: trans('Archive'),
                requireName: true,
                destructive: true,
                consequences: [
                    trans(
                        'The event leaves the public event list and the shop, and the registration type editor stops offering it. Its event page still opens for anyone holding the link.',
                    ),
                    trans('This cannot be undone. No mail is sent.'),
                ],
            };
        default:
            return {
                ...none,
                title: trans('Change the state of :name?', { name }),
                confirmLabel: trans(transition),
                consequences: [],
            };
    }
}
