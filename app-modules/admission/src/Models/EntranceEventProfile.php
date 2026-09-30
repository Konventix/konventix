<?php

declare(strict_types=1);

namespace Konventix\Admission\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Admission\Database\Factories\EntranceEventProfileFactory;
use Konventix\Admission\Enums\ReentryPolicy;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * Admission's own copy of the two Event facts the door must decide without a
 * network round trip (ADR-0033): the event-day calendar and the re-entry
 * policy.
 *
 * This is a read model of foreign data, the pattern `.ai/rules/src.md`
 * prescribes — Admission may not `use` Event's models (ADR-0004), so it
 * listens to `EventDaysChanged` and `EventReentryPolicyChanged` and keeps its
 * own row. Both payloads carry their complete current value, so the
 * projection replaces rather than patches and a replay converges.
 *
 * `ReentryPolicy` is re-declared in this module rather than imported from
 * Event for the same reason the grant kind is a string literal in
 * `IssueAdmissionsForRegistration`: the *value* is the contract, not the
 * class.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property ReentryPolicy $reentry_policy
 * @property list<array{day_id: string, date: string, sequence: int, label: string|null, day_ends_at?: string|null}>|null $days
 * @property mixed $door_checks
 * @property int|null $poll_seconds
 * @property int|null $stale_after_seconds
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EntranceEventProfile extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<EntranceEventProfileFactory> */
    use HasFactory, HasUlids;

    /**
     * ADR-0033 requires "frequently-synced" to be given a number before
     * build, without setting one. These are it: a 30s poll bounds the
     * cross-device duplicate window to roughly half a minute, and after 15
     * minutes without a successful sync the device declares itself stale and
     * degrades to signature-only — never to a closed door.
     */
    public const int DEFAULT_POLL_SECONDS = 30;

    public const int DEFAULT_STALE_AFTER_SECONDS = 900;

    /** The most event-wide checks one event may carry (spec §4.4). */
    public const int MAX_DOOR_CHECKS = 10;

    protected $fillable = [
        'event_id',
        'reentry_policy',
        'days',
        'door_checks',
        'poll_seconds',
        'stale_after_seconds',
    ];

    public function pollSeconds(): int
    {
        return $this->poll_seconds ?? self::DEFAULT_POLL_SECONDS;
    }

    public function staleAfterSeconds(): int
    {
        return $this->stale_after_seconds ?? self::DEFAULT_STALE_AFTER_SECONDS;
    }

    /**
     * The event day covering the given moment, or null when the calendar has
     * no day for it — which is a rejection at the door, not an error: an
     * admission is valid *on a day*, and a scan outside every day has no day
     * to be valid on (D-ADM-04).
     *
     * Dates are compared as plain Y-m-d strings in the event's own local
     * frame; ADR-0027 keeps event time as wall-clock local plus a timezone,
     * so the calendar's dates are local dates. The moment is therefore
     * converted into the event's zone (`eventTimezone()`) before its date is
     * read: a scan at 00:30 in Berlin in summer is 22:30 UTC the evening
     * before, and belongs to the new local day, not to the UTC one (#329
     * final review I1). That is the date the door device reads off its own
     * clock (`resources/js/entrance/lib/evaluate.ts`) and the one the hub's
     * `PresenceWindow` reads, so the core, the console, the attendee list,
     * the device and the hub resolve the same day. A moment already in the
     * event's zone converts to itself.
     *
     * @return array{day_id: string, date: string, sequence: int, label: string|null, day_ends_at?: string|null}|null
     */
    public function dayCovering(CarbonInterface $moment): ?array
    {
        $date = $moment->toImmutable()->setTimezone($this->eventTimezone())->format('Y-m-d');

        foreach ($this->days ?? [] as $day) {
            if ($day['date'] === $date) {
                return $day;
            }
        }

        return null;
    }

    /**
     * The event's IANA zone, from Admission's own event summary (the read
     * model of Event's `timezone`, ADR-0004). UTC while no summary has been
     * projected yet, the fallback `PresenceWindow` takes too. Read by the
     * profile's own brand, so it works on the admin host, where `BrandScope`
     * reads nothing, and asked afresh on every call rather than kept on the
     * model.
     */
    public function eventTimezone(): string
    {
        $timezone = EventSummary::withoutBrandScope()
            ->where('brand_id', $this->brand_id)
            ->where('event_id', $this->event_id)
            ->value('timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'UTC';
    }

    /**
     * The event-wide checks (D-ENT-05) as the door and the console read them.
     * A malformed stored entry is skipped rather than trusted, and an unknown
     * scope reads as `every_entry` — asking too often is the safe mistake at a
     * door.
     *
     * @return list<array{key: string, label: string, scope: 'first_entry'|'every_entry'}>
     */
    public function eventDoorChecks(): array
    {
        $raw = $this->door_checks;

        if (! is_array($raw)) {
            return [];
        }

        $checks = [];

        foreach ($raw as $check) {
            if (
                ! is_array($check)
                || ! is_string($check['key'] ?? null) || $check['key'] === ''
                || ! is_string($check['label'] ?? null) || $check['label'] === ''
            ) {
                continue;
            }

            $checks[] = [
                'key' => $check['key'],
                'label' => $check['label'],
                'scope' => ($check['scope'] ?? null) === 'first_entry' ? 'first_entry' : 'every_entry',
            ];
        }

        return $checks;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reentry_policy' => ReentryPolicy::class,
            'days' => 'array',
            'door_checks' => 'array',
        ];
    }

    protected static function newFactory(): EntranceEventProfileFactory
    {
        return EntranceEventProfileFactory::new();
    }
}
