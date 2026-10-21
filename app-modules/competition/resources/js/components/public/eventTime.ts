/**
 * A match time on the event's wall clock (ADR-0027, competition design §10a
 * "Time"). The helper moved to `@/lib/datetime` when every event time on the
 * site started to share it (ADR-0088); this module keeps the import path the
 * competition pages already use.
 *
 * `formatEventDateTime(iso, eventTimezone, options?)` renders the instant on
 * the event's clock in the reader's language and, for the standard rendering,
 * adds the zone's short name when the reader's own clock differs. Passing an
 * `options` set (a bare `HH:MM`) shapes the output yourself and leaves the hint
 * off unless `zoneHint: true` asks for it.
 */
export { formatEventDateTime } from '@/lib/datetime';
