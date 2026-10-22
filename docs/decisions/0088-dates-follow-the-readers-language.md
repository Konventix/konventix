# ADR-0088: Dates follow the reader's language; the operator's format gains "Automatic"

**Status:** accepted (2026-10-21; decision log Round 11, D-PLT-19 to D-PLT-22;
#569, 0.34.0). Amends the behaviour of #242 (the operator-wide date and time
format, which has no ADR of its own: Platform's SPEC "The operator's date and
time convention" is its record). Relies on ADR-0027 (event times are wall
clock plus a zone) and ADR-0068 (one translation catalog, the locale chain).

## Context

Feedback from Jonas (@tr345ure) on `event.show`, 0.33.0: the date of an event
is not shown in the language he chose. The cause sat in
`resources/js/lib/datetime.ts`: #242 let the operator pick a numeric pattern
(`DD.MM.YYYY`, `MM/DD/YYYY`, `YYYY-MM-DD`), and the helper derived the `Intl`
locale for everything it could not assemble from parts — a `dateStyle`, a month
name, a weekday — from that pattern. `DD.MM.YYYY` became `de-DE`, so an English
reader of a German operator's site read "20. November 2026". The event pages
made it worse: they printed the organizer's wall clock as the server
pre-formatted it (`Y-m-d H:i`, behind a `datetime-raw` marker), the hero block
carried its own `DD.MM.YYYY` formatter, and the ticket page, the ticket PDF and
the invitation expiries were server strings in the operator's pattern.

## Decision

1. **Words follow the language, digits follow the operator.** A worded date
   (month names, weekdays, `dateStyle`) is written in the language the page is
   translated into — `numberLocale(getActiveLanguage())`, so `de_formal` reads as
   `de` — whatever the operator's pattern is. A numeric date keeps the operator's
   pattern.
2. **The operator's format gains `automatic`**, on both `DateFormat` and
   `TimeFormat`. It hands the digits and the clock to the language too: German
   `08.09.2026 14:05`, English `09/08/2026 2:05 PM`. Browser: `Intl` with
   two-digit day and month. Server: Carbon's locale-aware `L` and `LT` under
   `Locales::within()`. A **new** operator starts on `automatic` (a migration
   changes the column defaults and widens `time_format` to 16 characters;
   `SET DEFAULT` rewrites no row); an operator that exists keeps what it holds.
3. **Event times travel as instants and are worded in the browser** (D-PLT-20,
   D-PLT-21). Every payload carries `startsAtInstant()->toIso8601String()` — ISO
   8601 with the zone's offset — beside `timezone`. `formatEventDateTime()` and
   `formatEventRange()` in `datetime.ts` render them on the **event's** clock in
   the reader's language, by default `dateStyle: 'medium'` with a short time and
   `Intl.DateTimeFormat#formatRange` collapsing what the ends share. The zone's
   short name (`timeZoneName: 'short'`, "CET" or "MEZ") is appended **only when the
   viewer's own clock reads differently** at that instant — two zones with the
   same offset (Berlin and Vienna) do not count. A caller that shapes the output
   itself (a bracket cell showing only `19:00`) gets no hint unless it asks
   (`zoneHint: true`). The wall clock stays the organizer's promise: it is the
   instant's rendering in the event's zone, and the admin edit form keeps
   `Y-m-d H:i:s` wall-clock parts (`EventData`) because it edits the promise
   itself.
4. **Server-rendered dates** (D-PLT-22). `OperatorDateTimeFormat` keeps the
   numeric methods (`date()`, `time()`, `dateTime()`) for invoices, credit notes,
   deadlines and everything else that is digits and separators, and gains the
   worded ones (`wordedDate()`, `wordedDateTime()`, `wordedRange()`): Carbon's
   locale-aware `ll`, so the word order is the language's rather than a pattern
   kept per locale. The ticket PDF words the event's time in the holder's
   language inside the page's `Locales::within()` window. An event's own
   wall-clock columns are passed without a zone, as `.ai/rules/tickets.md`
   requires. The ticket page, the claim page and the ticket manager no longer
   get server strings: they get ISO instants and word them in the browser.
5. **The guard.** `tests/Unit/DateTimeRenderingTest.php` fails a `datetime-raw`
   marker whose reason is "wall clock" or ADR-0027: an event time is not a raw
   value any more.

## Consequences

- A dateStyle on an English page is English whatever the operator picked; an
  operator on a fixed pattern sees no change to any numeric date.
- `competition/.../public/eventTime.ts` and `staffing/lib/roster.ts#formatRange`
  sit on the shared helper; new blocks use `formatEventDateTime()` /
  `formatEventRange()` and send ISO instants plus the zone.
- The public Token API reads `startsAt`/`endsAt` as ISO 8601 with the event
  zone's offset (declared `datetime` in the OpenAPI file) instead of the bare
  `Y-m-d H:i:s` wall clock; `timezone` still comes beside them and the import
  endpoint already accepted ISO.
- A mail payload string that is baked before the recipient's locale is resolved
  (`Messaging` resolves it at send time) uses the ambient locale under
  `automatic`; a fixed pattern is unaffected. No mail carries an event date
  today. Moving those listeners inside the recipient's `Locales::within()` window
  is a follow-up (Platform TODO).
- `Intl` has no English abbreviation for central European time: an English reader
  elsewhere sees "GMT+1" where a German one sees "MEZ".
- The landing page payload is cached for 60 seconds per event scope; for that
  minute after a deploy an old-shape payload (`Y-m-d H:i`) may still be served.
