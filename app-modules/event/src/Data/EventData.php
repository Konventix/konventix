<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Illuminate\Support\Str;
use Konventix\Event\Enums\AttendeeListVisibility;
use Konventix\Event\Enums\EventVisibility;
use Konventix\Event\Enums\ReentryPolicy;
use Konventix\Event\Models\Event;
use Spatie\LaravelData\Attributes\Validation\Date;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Timezone;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Single source of validation rules, Inertia props shape, and generated
 * TypeScript for the event form (ADR-0009).
 *
 * `startsAt`/`endsAt` are wall-clock strings (`Y-m-d H:i:s`), not instants —
 * ADR-0027. They are stored on the model verbatim; the model's
 * `startsAtInstant()`/`endsAtInstant()` accessors do the timezone conversion.
 */
#[TypeScript]
final class EventData extends Data
{
    public function __construct(
        #[Required, StringType, Max(255)]
        public readonly string $name,

        #[Required, StringType, Max(255), Regex('/^[a-z0-9]+(-[a-z0-9]+)*$/')]
        public readonly string $slug,

        #[Nullable, StringType, Max(500)]
        public readonly ?string $description,

        #[Required, Date]
        public readonly string $startsAt,

        #[Required, Date]
        public readonly string $endsAt,

        #[Required, Timezone]
        public readonly string $timezone,

        #[Required]
        public readonly EventVisibility $visibility,

        #[Required]
        public readonly ReentryPolicy $reentryPolicy,

        #[Nullable, Ulid]
        public readonly ?string $predecessorEventId = null,
        /** A media-library ULID (ADR-0035), owned by the event's brand; null for no banner (#292). */
        #[Nullable, Ulid]
        public readonly ?string $bannerMediaId = null,
        /** A media-library ULID owned by the event's brand; tickets show it instead of the banner. Null falls back to the banner. */
        #[Nullable, Ulid]
        public readonly ?string $ticketImageMediaId = null,
        /** ADR-0064 §1: the per-event attendee-list switch; `Off` when the form does not say. */
        public readonly AttendeeListVisibility $attendeeListVisibility = AttendeeListVisibility::Off,
        /** ADR-0089 §2: names on the public seat plan, for people who opted in; off when the form does not say. */
        public readonly bool $seatNamesPublic = false,
        /** #817 (ADR-0089, amendment #817): signed-in attendees see every occupied place's handle. */
        public readonly bool $seatNamesAttendees = false,
        /**
         * #309: the slug an older system published this event under;
         * `/events/{legacySlug}` answers 301 onto the canonical `slug`.
         * Null for none. The Actions refuse a collision with any event's
         * `slug` or another event's `legacySlug` in the brand. Lowercased
         * before validation (`prepareForPipeline()`), so an old link pasted
         * with capitals is stored the way the redirect looks it up.
         */
        #[Nullable, StringType, Max(255), Regex('/^[a-z0-9]+(-[a-z0-9]+)*$/')]
        public readonly ?string $legacySlug = null,
    ) {}

    /**
     * #309: a legacy slug is stored lowercase, because the redirect matches
     * an incoming segment lowercased — an old system's links may carry
     * capitals (`/events/SXLAN-2026`). Runs before the validation pipe, so
     * the lowercase-only `Regex` above judges the value that is stored.
     *
     * @param  array<array-key, mixed>  $properties
     * @return array<array-key, mixed>
     */
    public static function prepareForPipeline(array $properties): array
    {
        if (is_string($properties['legacySlug'] ?? null)) {
            $properties['legacySlug'] = Str::lower($properties['legacySlug']);
        }

        return $properties;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            // Cross-field, so it cannot live on the `endsAt` attribute alone.
            'endsAt' => ['after:startsAt'],
        ];
    }

    /**
     * Explicit projection from the model rather than relying on automatic
     * reflection-based normalization: `starts_at`/`ends_at` are Eloquent
     * `datetime` casts (Carbon instances), and this keeps their wall-clock
     * string representation unambiguous instead of round-tripping through a
     * Carbon-to-string cast (ADR-0027).
     */
    public static function fromModel(Event $event): self
    {
        return new self(
            name: $event->name,
            slug: $event->slug,
            description: $event->description,
            startsAt: $event->starts_at->format('Y-m-d H:i:s'),
            endsAt: $event->ends_at->format('Y-m-d H:i:s'),
            timezone: $event->timezone,
            visibility: $event->visibility,
            reentryPolicy: $event->reentry_policy,
            predecessorEventId: $event->predecessor_event_id,
            bannerMediaId: $event->banner_media_id,
            ticketImageMediaId: $event->ticket_image_media_id,
            attendeeListVisibility: $event->attendee_list_visibility,
            seatNamesPublic: $event->seat_names_public,
            seatNamesAttendees: $event->seat_names_attendees,
            legacySlug: $event->legacy_slug,
        );
    }
}
