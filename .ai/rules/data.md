---
paths:
  - 'app-modules/*/src/Data/**'
---

# Data

## Never name a static Data method from* unless it is a magic creator
laravel-data treats ANY public static `from*` method on a Data class as a magic creation method and routes casts/`from()` through it by best-match signature. A helper like `fromEventPayload(array $payload)` silently hijacks the Eloquent JSON cast (which stores camelCase keys) and blows up with "Undefined array key". Name such helpers `of*`/`make*` instead — see BillingPartyData::ofEventPayload.

## A Data class sends an instant with its offset: `toIso8601String()`, never `format('Y-m-d H:i')` (#208, #217, #238)
`->format('Y-m-d H:i')` (and `toDateTimeString()`, `toDateTimeLocalString()`, `toTimeString()`) on a UTC Carbon drops the offset, so the browser reads the digits as its own clock and the console shows 21:55 where the reader's clock said 23:55 — the zone is applied a second time, or not at all. Send `toIso8601String()` and let the page print it with `formatDateTime()` inside a `<time :datetime="…">` (`.ai/rules/js.md`, "A `datetime-local` control is a wall clock"); a calendar day is `toDateString()` and `formatCalendarDate()`. `tests/Unit/DateTimeRenderingTest.php` scans every `app-modules/*/src/Data` for an hour in a `format()` pattern without a zone token, and for the Carbon shortcuts above, and fails the build. The only classes that may print a wall clock are the ones listed in `WALL_CLOCK_DATA_CLASSES` there, each with its reason (the event form's ADR-0027 fields, the programme grid's cells on the event's own clock) — add a class to it only for an event time, and say why; a list entry that no longer has such a call fails too. A pattern held in a constant has no literal to read and `(string) $carbon` casts through Carbon's zone-less default; the scan cannot see either, so do not write them.

## A Data class or `#[TypeScript]` enum change ships with its regenerated `resources/js/types/generated/<module>.d.ts`
Run `php artisan typescript:transform` and commit the directory; `verify:format` fails on a stale or missing file (#579). `.ai/rules/js.md` has the layout and what to do when a generated file conflicts in a rebase.
