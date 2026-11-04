import type { App } from 'vue';
import { ref } from 'vue';
import { numberLocale } from '@/lib/numberLocale';
import { activeLanguage, renderContext } from '@/lib/renderContext';

/**
 * One shared way to put a timestamp on screen.
 *
 * Two things decide how a date reads, and they are deliberately not the same
 * thing (ADR-0088, #242, D-PLT-19):
 *
 * - **Words follow the language.** A `dateStyle`, a month name, a weekday is
 *   worded in the language the page is translated into
 *   (`activeLanguage()`, the locale the server resolved for the viewer —
 *   `de_formal` reads as `de`), never in the one the operator's numeric
 *   pattern happens to belong to. An English reader of a German operator's
 *   site gets "Nov 20, 2026", not "20.11.2026".
 * - **Digits follow the operator.** The numeric `DD.MM.YYYY` / `MM/DD/YYYY` /
 *   `YYYY-MM-DD` pattern and the 12/24-hour clock are the operator's choice
 *   (#242) — unless the operator chose `automatic`, which hands the digits to
 *   the language as well.
 *
 * System timestamps — when a registration was submitted, when an order was
 * placed — are instants and reach the browser as ISO 8601 with an offset
 * (ADR-0027 keeps event times, and only those, as the organizer's wall clock
 * plus a zone label). The zone such an instant should be *shown* in is the
 * reader's, and the browser is the only party that knows it, so the
 * conversion belongs here rather than in a `format()` call on the server —
 * which is what used to print a UTC 21:55 to a reader in Berlin whose clock
 * said 23:55.
 *
 * Formatters are cached per option set: building an `Intl.DateTimeFormat` is
 * the expensive part, and a list re-renders often.
 */
const defaults: Intl.DateTimeFormatOptions = {
    dateStyle: 'medium',
    timeStyle: 'short',
};

/**
 * What the viewing person's own settings say about time.
 *
 * `timezone` is `users.timezone` off the shared `auth.user` prop (#243) —
 * null for a guest and for an account that never set one, and the browser's
 * zone answers then. It is module state rather than a parameter on every
 * call because the alternative is threading the same value through some
 * forty call sites, where the one that forgets is a wrong hour on a page
 * nobody re-reads.
 */
export type DateFormat =
    'DD.MM.YYYY' | 'MM/DD/YYYY' | 'YYYY-MM-DD' | 'automatic';

export type TimeFormat = '24h' | '12h' | 'automatic';

export type DateTimeSettings = {
    timezone: string | null;
    dateFormat: DateFormat;
    timeFormat: TimeFormat;
};

const settings: DateTimeSettings = {
    timezone: null,
    dateFormat: 'DD.MM.YYYY',
    timeFormat: '24h',
};

/**
 * What a preview is rendering under right now (`withDateTimeSettings`), set
 * for the duration of one synchronous call and nothing longer.
 */
let preview: DateTimeSettings | null = null;

/**
 * The settings every formatter below reads, in order of precedence:
 *
 * 1. a preview in progress (`withDateTimeSettings`);
 * 2. the settings of the render the caller is part of. Under SSR the process
 *    serves many visitors at once and each render has awaits in it, so the
 *    settings travel with the Vue app (`provideRenderContext`, `withApp`) and
 *    are found through `inject`, never through state the process shares: one
 *    visitor's HTML cannot be written in another's zone (#653);
 * 3. the module settings, which `configureDateTime` sets from the page props
 *    on every visit in the browser, where there is one visitor. Under SSR
 *    nothing writes them, so a caller that reaches them without a render
 *    context (after an `await` in an async `setup`) gets the defaults,
 *    never somebody else's.
 */
function current(): DateTimeSettings {
    return preview ?? renderContext()?.dateTime ?? settings;
}

/**
 * The settings a page's shared props describe: the viewing person's zone
 * (`auth.user.timezone`, #243) and the operator's date and time conventions
 * (#242). A page that had to ask for them itself is a page that could forget
 * to, which is why this is not a per-page prop.
 */
export function dateTimeSettingsOf(props?: {
    auth?: { user?: { timezone?: string | null } | null } | null;
    dateTimeFormat?: { date?: DateFormat; time?: TimeFormat } | null;
}): DateTimeSettings {
    return {
        timezone: props?.auth?.user?.timezone ?? null,
        dateFormat: props?.dateTimeFormat?.date ?? 'DD.MM.YYYY',
        timeFormat: props?.dateTimeFormat?.time ?? '24h',
    };
}

/**
 * Applied once per Inertia visit from `app.ts`, out of the page props, in
 * the browser only. Under SSR the settings are per render and never written
 * here (see `current`).
 */
export function configureDateTime(next: Partial<DateTimeSettings>): void {
    if (next.timezone !== undefined) {
        settings.timezone = next.timezone;
    }

    if (next.dateFormat !== undefined) {
        settings.dateFormat = next.dateFormat;
    }

    if (next.timeFormat !== undefined) {
        settings.timeFormat = next.timeFormat;
    }
}

/**
 * Renders something under settings other than the ones in force, and puts
 * them back afterwards: the operator settings page previewing a format it
 * has not saved yet, and nothing else. Synchronous by construction: the
 * preview is module state for the length of the call, so one that awaited
 * anything would leak its own choice into whatever rendered next.
 */
export function withDateTimeSettings<T>(
    overrides: Partial<DateTimeSettings>,
    render: () => T,
): T {
    const previous = preview;

    preview = { ...current(), ...overrides };

    try {
        return render();
    } finally {
        preview = previous;
    }
}

/**
 * The zone every timestamp on screen is rendered in: the person's own
 * setting when they have one, their browser's when they do not.
 */
export function viewerTimezone(): string {
    return current().timezone ?? browserTimezone();
}

const formatters = new Map<string, Intl.DateTimeFormat>();

/**
 * `Intl` text with its exotic spaces made plain. CLDR 42 put a narrow
 * no-break space before the am/pm marker and thin spaces around a range's dash;
 * engines disagree on whether to ship them — Node and Safari do, Chrome patches
 * them back to a plain space — so the same instant read back differently on
 * the server that rendered it and in the browser that hydrates it, and Vue
 * logs a text mismatch on every English 12-hour date (#653, SSR). Plain spaces
 * everywhere give both sides the same string, and read the same.
 */
function plain(text: string): string {
    return text.replace(/[\u202f\u2009\u00a0]/g, ' ');
}

/**
 * The locale every worded date is written in: the one the page is translated
 * into, read the way money and numbers read it (`numberLocale()`), so a
 * German page never carries an English month and the other way round. The
 * `_formal` overlay is a wording variant of its base, not a date format —
 * `de_formal` is `de`, which `Intl` writes exactly as `de-DE`.
 *
 * Resolved on every call rather than captured: the active language moves
 * with each Inertia visit that arrives in another locale (ADR-0068 §4), and
 * under SSR the module is shared by every request the process serves.
 */
export function dateLocale(): string {
    const active = activeLanguage();
    let locale = locales.get(active);

    if (locale === undefined) {
        locale = numberLocale(active);
        locales.set(active, locale);
    }

    return locale;
}

/** `numberLocale()` asks `Intl` whether it knows the tag; a table asks per cell. */
const locales = new Map<string, string>();

function formatter(
    options: Intl.DateTimeFormatOptions,
    forLocale: string | undefined = undefined,
): Intl.DateTimeFormat {
    const key = `${forLocale ?? ''}|${JSON.stringify(options)}`;
    let cached = formatters.get(key);

    if (cached === undefined) {
        cached = new Intl.DateTimeFormat(forLocale, options);
        formatters.set(key, cached);
    }

    return cached;
}

/**
 * The viewer's zone folded into an option set, unless the caller named one
 * itself — a page that deliberately renders a fixed zone (a test, a legal
 * text that has to say UTC) keeps it.
 */
function inViewerZone(
    options: Intl.DateTimeFormatOptions,
): Intl.DateTimeFormatOptions {
    const zoned =
        options.timeZone === undefined
            ? { ...options, timeZone: viewerTimezone() }
            : options;

    // The operator's clock, unless the caller pinned one itself — or the
    // operator left it to the language (`automatic`), in which case `Intl`
    // picks the clock the locale uses. `hour12` and `hourCycle` are the same
    // knob to `Intl`, so setting ours over a caller's `hourCycle` would
    // silently override it.
    if (
        current().timeFormat === 'automatic' ||
        zoned.hour12 !== undefined ||
        zoned.hourCycle !== undefined
    ) {
        return zoned;
    }

    return {
        ...zoned,
        hourCycle: current().timeFormat === '12h' ? 'h12' : 'h23',
    };
}

const pad = (part: number): string => String(part).padStart(2, '0');

/**
 * A date written the operator's way. Assembled from the parts rather than
 * left to a locale, so this and `Operators\OperatorDateTimeFormat` on the
 * server produce the identical string for the identical setting — which is
 * the whole point of the setting being operator-wide.
 *
 * `automatic` is the one setting that is a locale rather than a pattern:
 * the day, month and year go through `Intl` in the page's language, with
 * two-digit day and month so the string matches Carbon's `L` on the server
 * (`08.09.2026` in German, `09/08/2026` in English).
 */
function writeDate(year: number, month: number, day: number): string {
    switch (current().dateFormat) {
        case 'MM/DD/YYYY':
            return `${pad(month)}/${pad(day)}/${year}`;
        case 'YYYY-MM-DD':
            return `${year}-${pad(month)}-${pad(day)}`;
        case 'automatic':
            return formatter(
                {
                    timeZone: 'UTC',
                    numberingSystem: 'latn',
                    year: 'numeric',
                    month: '2-digit',
                    day: '2-digit',
                },
                dateLocale(),
            ).format(Date.UTC(year, month - 1, day, 12));
        default:
            return `${pad(day)}.${pad(month)}.${year}`;
    }
}

/**
 * A time on the operator's clock. `2:05 PM` rather than `02:05 PM`: a
 * leading zero on an am/pm hour is not how anybody writes one, and PHP's
 * `g:i A` on the server does not write one either.
 */
function writeTime(hour: number, minute: number): string {
    if (current().timeFormat === 'automatic') {
        // The language's own clock (`14:05` in German, `2:05 PM` in English).
        // `Intl` separates the am/pm marker with a narrow no-break space; the
        // 12-hour pattern above writes a plain one, and the two read alike.
        return formatter(
            {
                timeZone: 'UTC',
                numberingSystem: 'latn',
                hour: 'numeric',
                minute: '2-digit',
            },
            dateLocale(),
        )
            .format(Date.UTC(1970, 0, 1, hour, minute))
            .replace(/[\u202f\u00a0]/g, ' ');
    }

    if (current().timeFormat === '12h') {
        const period = hour < 12 ? 'AM' : 'PM';

        return `${hour % 12 === 0 ? 12 : hour % 12}:${pad(minute)} ${period}`;
    }

    return `${pad(hour)}:${pad(minute)}`;
}

/**
 * A plain `YYYY-MM-DD` read as the day it names rather than as an instant.
 * `null` for anything else, which is the caller's signal to treat the value
 * as a timestamp instead.
 */
function calendarDayParts(
    value: string,
): { year: number; month: number; day: number } | null {
    const parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);

    return parts === null
        ? null
        : {
              year: Number(parts[1]),
              month: Number(parts[2]),
              day: Number(parts[3]),
          };
}

/**
 * The date part of a timestamp, in the operator's format and the reader's
 * zone. A calendar date — a repayment deadline, an invoice's due date — is
 * printed as the day it names in every zone there is (#186/#197): read as an
 * instant it would be the day before for a reader west of Greenwich, a day
 * earlier than the sweep that enforces it.
 */
export function formatDate(value: string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    const day = calendarDayParts(value);

    if (day !== null) {
        return writeDate(day.year, day.month, day.day);
    }

    const instant = new Date(value);

    if (Number.isNaN(instant.getTime())) {
        return value;
    }

    const clock = wallClockParts(instant, viewerTimezone());

    return writeDate(clock.year, clock.month, clock.day);
}

/**
 * The time part of a timestamp, in the operator's format and the reader's
 * zone. A bare `HH:MM` — what `<input type="time">` speaks — is a wall clock
 * with no date to hang an offset on, and is written out as typed: the
 * operator's 12/24-hour choice is the only thing that changes it.
 */
export function formatTime(value: string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    const wallClock = /^(\d{2}):(\d{2})(?::\d{2})?$/.exec(value);

    if (wallClock !== null) {
        return writeTime(Number(wallClock[1]), Number(wallClock[2]));
    }

    const instant = new Date(value);

    if (Number.isNaN(instant.getTime())) {
        return value;
    }

    const clock = wallClockParts(instant, viewerTimezone());

    return writeTime(clock.hour, clock.minute);
}

/**
 * The wall clock a zone reads for one instant, as the six numbers that make
 * it up. `Intl` is the only zone database the browser exposes, so the
 * conversion goes through a formatter rather than arithmetic on offsets we
 * would have to keep a table of.
 */
function wallClockParts(
    instant: Date,
    zone: string,
): { year: number; month: number; day: number; hour: number; minute: number } {
    const parts = formatter({
        timeZone: zone,
        hourCycle: 'h23',
        numberingSystem: 'latn',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
    }).formatToParts(instant);

    const value = (type: Intl.DateTimeFormatPartTypes): number =>
        Number(parts.find((part) => part.type === type)?.value ?? '0');

    return {
        year: value('year'),
        month: value('month'),
        day: value('day'),
        hour: value('hour'),
        minute: value('minute'),
    };
}

/**
 * How far a zone is from UTC at one instant, in milliseconds — read off the
 * wall clock rather than assumed, so a summer instant and a winter one in
 * the same zone get different answers.
 */
function zoneOffset(instant: Date, zone: string): number {
    const clock = wallClockParts(instant, zone);

    return (
        Date.UTC(
            clock.year,
            clock.month - 1,
            clock.day,
            clock.hour,
            clock.minute,
        ) -
        // The seconds and milliseconds `wallClockParts` drops are the same on
        // both sides of the subtraction for every zone in the database, so
        // rounding the instant down keeps the difference exact.
        Math.floor(instant.getTime() / 60_000) * 60_000
    );
}

/**
 * An ISO 8601 instant as the reader's own date and time. An absent value
 * renders as nothing, and a value that is not a date at all is passed
 * through unchanged rather than becoming "Invalid Date" on a public page.
 */
export function formatDateTime(
    value: string | null | undefined,
    options: Intl.DateTimeFormatOptions = {},
): string {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    const instant = new Date(value);

    if (Number.isNaN(instant.getTime())) {
        return value;
    }

    // No option set means the operator's own convention, assembled part by
    // part so the console, the form echo and the invoice agree to the
    // character. A caller that shapes the output itself — a worded date, a
    // zone name — goes through `Intl` in the page's language, on the
    // operator's clock.
    if (Object.keys(options).length === 0) {
        // A plain `YYYY-MM-DD` is a day and has no time to print: joining the
        // two branches gave the day from the calendar reading and the time
        // from an instant reading of the same string (review finding 9).
        return calendarDayParts(value) === null
            ? `${formatDate(value)} ${formatTime(value)}`
            : formatCalendarDate(value);
    }

    return plain(
        formatter(
            inViewerZone({ ...defaults, ...options }),
            dateLocale(),
        ).format(instant),
    );
}

/**
 * A calendar date — `2026-09-14` — as the reader's own wording, and
 * deliberately *not* through `formatDateTime()` (#186/#197 review finding 5).
 *
 * A repayment deadline, an invoice's due date or an issue date is a day, not
 * an instant: `repay_due_on` is written as `startOfDay()->addDays(n)` and
 * stored in a `date` column, so there is no time in it to convert. Handing
 * `2026-09-14` to `new Date()` parses it as UTC midnight, and a reader west
 * of Greenwich would then be told the deadline is the 13th — a day earlier
 * than the sweep that enforces it.
 *
 * So the parts are read off the string and handed to a *local* `Date`, which
 * has the same calendar date in every zone there is. A value that is not a
 * plain date falls through to `formatDateTime()`, which handles instants and
 * passes anything unparseable through unchanged.
 */
export function formatCalendarDate(
    value: string | null | undefined,
    options?: Intl.DateTimeFormatOptions,
): string {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    const day = calendarDayParts(value);

    if (day === null) {
        return formatDateTime(value, options ?? {});
    }

    // Without an option set this is `formatDate()`'s calendar branch, which
    // is the operator's own pattern (#242) and needs no `Intl` at all.
    if (options === undefined) {
        return writeDate(day.year, day.month, day.day);
    }

    const date = new Date(day.year, day.month - 1, day.day);

    // Deliberately *not* `inViewerZone()`: the parts above were read into a
    // local `Date`, and rendering that in another zone would undo exactly
    // the day-shift this function exists to prevent.
    return plain(
        formatter({ ...options, timeStyle: undefined }, dateLocale()).format(
            date,
        ),
    );
}

/**
 * The option set for a timestamp that has to say which zone it is in — a
 * legal effective date, read by an operator in Berlin and a colleague in
 * Lisbon, is one instant and two wall clocks, with nothing on screen to
 * tell them apart.
 *
 * Spelled out component by component rather than with `dateStyle`/
 * `timeStyle`: those two are mutually exclusive with `timeZoneName`, and
 * the zone is the whole point. The explicit `undefined`s override the
 * defaults `formatDateTime()` merges in.
 */
export const withZoneName: Intl.DateTimeFormatOptions = {
    dateStyle: undefined,
    timeStyle: undefined,
    year: 'numeric',
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    timeZoneName: 'short',
};

/**
 * The `datetime-local` round trip.
 *
 * A `datetime-local` control speaks wall clock and nothing else: it hands
 * back `YYYY-MM-DDTHH:MM` with no zone attached. A server that reads that
 * string in `config('app.timezone')` is guessing whose clock it was, and on
 * a UTC deployment it guesses wrong for every operator who is not on it —
 * #202 for a policy version's effective date, #237 for a registration type's
 * sales window, where an operator in Berlin typed 10:17 and the landing page
 * announced 12:17. The browser is the only party that knows the zone, so the
 * resolution happens here, on the way out and on the way back.
 *
 * These two belong beside `formatDateTime()` for the same reason it exists:
 * an instant is stored, a wall clock is shown, and the conversion between
 * them is the browser's job — one implementation of it, not one per form.
 */

/**
 * The stored instant as the reader's own wall clock, in the format
 * `datetime-local` accepts. An unparsable or absent value leaves the field
 * empty rather than showing `Invalid Date`.
 */
export function toLocalDateTimeInput(
    value: string | null | undefined,
    zone: string = viewerTimezone(),
): string {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const clock = wallClockParts(date, zone);

    return (
        `${clock.year}-${pad(clock.month)}-${pad(clock.day)}` +
        `T${pad(clock.hour)}:${pad(clock.minute)}`
    );
}

/**
 * The typed wall clock as an absolute instant, which is the only form the
 * server can store without guessing whose clock it was.
 */
export function toInstant(
    value: string,
    zone: string = viewerTimezone(),
): string | null {
    const typed = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/.exec(
        value,
    );

    if (typed === null) {
        return null;
    }

    // The digits read as if they were UTC. They are not: they are a wall
    // clock in `zone`, and the instant behind them is that many milliseconds
    // the other way.
    const asUtc = Date.UTC(
        Number(typed[1]),
        Number(typed[2]) - 1,
        Number(typed[3]),
        Number(typed[4]),
        Number(typed[5]),
        Number(typed[6] ?? '0'),
    );

    // Twice, because the offset depends on the instant we are still looking
    // for: the first pass lands within an hour of it, which is close enough
    // for the second to read the offset that actually applies — the reason a
    // date the morning after a DST change comes out right.
    const approximate = asUtc - zoneOffset(new Date(asUtc), zone);

    return new Date(
        asUtc - zoneOffset(new Date(approximate), zone),
    ).toISOString();
}

let resolvedBrowserTimezone: string | null = null;

/**
 * True while the browser zone has to read UTC: in the SSR process for good
 * (`pinBrowserZoneForServer`), and in a browser from the moment it starts
 * hydrating server markup until it is done.
 */
const hydrating = ref(false);

/**
 * The zone the reader's browser is in, for a hint that has to name it —
 * "Times in your timezone (Europe/Berlin)".
 *
 * A function rather than a module constant, and resolved on call rather than
 * at import: under SSR this module is imported once per process, so a constant
 * captured at import is a value frozen before any request exists. Memoised
 * only in the browser, where it cannot change without a reload.
 *
 * On the SSR server there is no reader yet, so it answers UTC — a fixed value
 * rather than the render host's own zone, which would make the markup depend
 * on where the SSR process happens to run. The browser answers the same while
 * it hydrates that markup (`deferBrowserZoneUntilHydrated`), so server and
 * client agree on the first render, and then switches to its own zone: the
 * reactive flag below re-renders every date that read it. A *stated* zone
 * (`users.timezone`) is what makes a server-rendered timestamp right from the
 * first byte; a reader with none sees UTC until the page is interactive.
 */
export function browserTimezone(): string {
    if (hydrating.value) {
        return 'UTC';
    }

    if (typeof window === 'undefined') {
        return Intl.DateTimeFormat().resolvedOptions().timeZone;
    }

    return (resolvedBrowserTimezone ??=
        Intl.DateTimeFormat().resolvedOptions().timeZone);
}

/**
 * Called from `withApp` under SSR: the process renders for readers it knows
 * nothing about, so their zone reads UTC whatever zone the host runs in.
 */
export function pinBrowserZoneForServer(): void {
    hydrating.value = true;
}

/**
 * Called from `withApp` in the browser. When the page arrived server-rendered,
 * the browser's zone stays out of the first render (see `browserTimezone`) and
 * comes in once `mount` — which hydrates synchronously — has returned. A page
 * the client renders from scratch has nothing to agree with and reads its zone
 * at once.
 */
export function deferBrowserZoneUntilHydrated(app: App): void {
    if (
        typeof document === 'undefined' ||
        !document.getElementById('app')?.hasAttribute('data-server-rendered')
    ) {
        return;
    }

    hydrating.value = true;

    const mount = app.mount.bind(app);

    app.mount = ((...args: Parameters<App['mount']>) => {
        try {
            return mount(...args);
        } finally {
            hydrating.value = false;
        }
    }) as App['mount'];
}

/**
 * The calendar day (`YYYY-MM-DD`) an instant falls on in `timezone` — the
 * zone's own wall clock, whatever the reader's zone or clock setting. Sortable
 * as text, so two instants compare by day with `<` / `>`.
 */
export function calendarDayInZone(instant: string, timezone: string): string {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone: timezone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date(instant));
}

/**
 * Event times (ADR-0027, ADR-0088).
 *
 * An event's `starts_at`/`ends_at` are the organizer's wall clock plus an IANA
 * zone, and reach the browser as the *instant* that wall clock is — ISO 8601
 * with the zone's offset, `2026-11-20T18:00:00+01:00` — together with the
 * zone's name. The two helpers below render that instant on the **event's**
 * clock, whoever is looking: a guest whose profile says New York is still
 * standing in Berlin, and "doors at 18:00" must read 18:00 to them. Printing
 * the organizer's digits and the browser's conversion are the same thing
 * there, which is why no page needs a hand-rolled wall-clock string.
 *
 * Words follow the reader's language (`dateLocale()`), digits and the clock
 * follow the operator's setting, exactly as for every other timestamp.
 *
 * A zone hint — the short abbreviation `Intl` knows, "CET" or "MEZ" — is
 * appended **only when the viewer's own clock would read differently**
 * (D-PLT-20): a reader in Berlin needs no label for a Berlin event, one in
 * Lisbon does. Two zones that read the same wall clock at that instant (Berlin
 * and Vienna) do not count as different.
 */
export type EventFormatOptions = Intl.DateTimeFormatOptions & {
    /**
     * Whether to append the event zone's short name when the viewer's clock
     * differs. On by default for the standard rendering (no `Intl` options);
     * off by default when the caller shapes the output itself — a bracket cell
     * that prints only "19:00" — which can still ask for it with `true`.
     */
    zoneHint?: boolean;
};

function splitEventOptions(options: EventFormatOptions): {
    shape: Intl.DateTimeFormatOptions;
    hint: boolean;
} {
    const { zoneHint, ...intl } = options;
    const standard = Object.keys(intl).length === 0;

    // The caller's options lay over the standard shape, as they do in
    // `formatDateTime()`: a date-only rendering says `timeStyle: undefined`.
    return { shape: { ...defaults, ...intl }, hint: zoneHint ?? standard };
}

function validInstant(value: string | null | undefined): Date | null {
    if (value === null || value === undefined || value === '') {
        return null;
    }

    const instant = new Date(value);

    return Number.isNaN(instant.getTime()) ? null : instant;
}

/**
 * " (CET)" when the viewer's clock differs from the event's at any of these
 * instants, else nothing.
 */
function eventZoneHint(
    instants: readonly Date[],
    eventTimezone: string | null,
): string {
    if (eventTimezone === null || instants.length === 0) {
        return '';
    }

    const viewer = viewerTimezone();

    if (
        viewer === eventTimezone ||
        instants.every(
            (at) => zoneOffset(at, viewer) === zoneOffset(at, eventTimezone),
        )
    ) {
        return '';
    }

    const name = formatter(
        { timeZone: eventTimezone, timeZoneName: 'short' },
        dateLocale(),
    )
        .formatToParts(instants[0])
        .find((part) => part.type === 'timeZoneName')?.value;

    return name === undefined ? '' : ` (${name})`;
}

/**
 * An event instant — `2026-11-20T18:00:00+01:00` — on the event's clock:
 * `Nov 20, 2026, 6:00 PM` in English, `20.11.2026, 18:00` in German, plus a
 * zone hint when the viewer's clock differs.
 *
 * `eventTimezone` is the IANA name the page was sent next to the instant; a
 * null one (a projection that has not heard of the event yet) falls back to
 * the viewer's own zone and never adds a hint. `options` shapes the output
 * like `formatDateTime()`'s; the zone always wins over one passed in, because
 * naming the event's zone is the point. An absent value renders as nothing and
 * an unparseable one passes through, as everywhere else in this file.
 */
export function formatEventDateTime(
    value: string | null | undefined,
    eventTimezone: string | null,
    options: EventFormatOptions = {},
): string {
    const instant = validInstant(value);

    if (instant === null) {
        return value ?? '';
    }

    const { shape, hint } = splitEventOptions(options);
    const text = formatDateTime(value, {
        ...shape,
        ...(eventTimezone === null ? {} : { timeZone: eventTimezone }),
    });

    return hint ? text + eventZoneHint([instant], eventTimezone) : text;
}

/**
 * An event's start and end as one range on the event's clock, through
 * `Intl.DateTimeFormat#formatRange` (D-PLT-21): what the two ends share is
 * said once — `Nov 20, 6:00 PM – 10:00 PM, 2026` for an evening,
 * `20.11.2026, 18:00 – 22.11.2026, 13:00` for a weekend — and the zone hint
 * of `formatEventDateTime()` follows once, at the end.
 *
 * The standard shape is `dateStyle: 'medium'` with a short time. Pass a
 * time-only option set for a range inside one day (a shift) and the date
 * drops out of it. If one end is missing or not a date the other is printed
 * on its own, and a browser without `formatRange` gets the two ends joined by
 * an en dash.
 */
export function formatEventRange(
    startValue: string | null | undefined,
    endValue: string | null | undefined,
    eventTimezone: string | null,
    options: EventFormatOptions = {},
): string {
    const start = validInstant(startValue);
    const end = validInstant(endValue);
    const { shape, hint } = splitEventOptions(options);
    const zoned = {
        ...shape,
        ...(eventTimezone === null ? {} : { timeZone: eventTimezone }),
    };

    // Each end on its own, joined by an en dash: for an end that is missing
    // or not a date, a browser without `formatRange`, or a range that runs
    // backwards, which some engines refuse.
    const joined = (): string =>
        [startValue, endValue]
            .filter(
                (value): value is string =>
                    value !== null && value !== undefined && value !== '',
            )
            .map((value) => formatDateTime(value, zoned))
            .join(' – ');

    let text: string;

    try {
        text =
            start !== null && end !== null
                ? plain(
                      formatter(inViewerZone(zoned), dateLocale()).formatRange(
                          start,
                          end,
                      ),
                  )
                : joined();
    } catch {
        text = joined();
    }

    return hint
        ? text +
              eventZoneHint(
                  [start, end].filter((at): at is Date => at !== null),
                  eventTimezone,
              )
        : text;
}
