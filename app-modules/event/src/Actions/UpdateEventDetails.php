<?php

declare(strict_types=1);

namespace Konventix\Event\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Event\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Event\Actions\Concerns\GuardsEventSlugs;
use Konventix\Event\Data\EventData;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Events\EventAttendeeListPolicyChanged;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventReentryPolicyChanged;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\EventSeatNamesPolicyChanged;
use Konventix\Event\Events\EventStateChangeRecorded;
use Konventix\Event\Models\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Media\MediaLibrary;

/**
 * Updates an event's details from the form Data (ADR-0009). Emits
 * `EventDetailsUpdated` for display changes and — when the schedule
 * actually moved — `EventRescheduled`, the event half the system cares
 * about (SPEC.md: it invalidates schedules, shift plans, bookings).
 */
final class UpdateEventDetails implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand, GuardsEventSlugs;

    public function __construct(
        private readonly MediaLibrary $media,
        private readonly SyncEventDays $syncEventDays,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::UpdateEvent;
    }

    /** R19: the event's brand must be in the console scope. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * `$days` null leaves the day set as it is (the token API and the
     * seeders never send one); a list replaces it through the inner
     * `SyncEventDays` in this transaction, so a failed save changes nothing
     * (R20, addendum §5 #9).
     *
     * @param  list<array{date: string, label: string|null, day_ends_at?: string|null}>|null  $days
     */
    public function handle(Event $event, EventData $data, ?array $days = null): Event
    {
        return DB::transaction(function () use ($event, $data, $days): Event {
            $this->guardSlugs($event->brand_id, $data->slug, $data->legacySlug, $event->id);
            $this->guardOwnedMedia($event->brand_id, $data->bannerMediaId, 'bannerMediaId');
            $this->guardOwnedMedia($event->brand_id, $data->ticketImageMediaId, 'ticketImageMediaId');

            $previousBanner = $event->banner_media_id;
            $previousTicketImage = $event->ticket_image_media_id;

            $rescheduled = $event->starts_at->format('Y-m-d H:i:s') !== $data->startsAt
                || $event->ends_at->format('Y-m-d H:i:s') !== $data->endsAt
                || $event->timezone !== $data->timezone;

            $reentryPolicyChanged = $event->reentry_policy !== $data->reentryPolicy;
            $attendeeListPolicyChanged = $event->attendee_list_visibility !== $data->attendeeListVisibility;
            $seatNamesPolicyChanged = $event->seat_names_public !== $data->seatNamesPublic
                || $event->seat_names_attendees !== $data->seatNamesAttendees;

            $event->forceFill([
                'name' => $data->name,
                'slug' => $data->slug,
                'legacy_slug' => $data->legacySlug,
                'description' => $data->description,
                'banner_media_id' => $data->bannerMediaId,
                'ticket_image_media_id' => $data->ticketImageMediaId,
                'starts_at' => $data->startsAt,
                'ends_at' => $data->endsAt,
                'timezone' => $data->timezone,
                'visibility' => $data->visibility,
                'reentry_policy' => $data->reentryPolicy,
                'attendee_list_visibility' => $data->attendeeListVisibility,
                'seat_names_public' => $data->seatNamesPublic,
                'seat_names_attendees' => $data->seatNamesAttendees,
                'predecessor_event_id' => $data->predecessorEventId,
            ])->save();

            $this->syncMediaUsage($event, 'event', $previousBanner, $event->banner_media_id);
            $this->syncMediaUsage($event, 'event_ticket_image', $previousTicketImage, $event->ticket_image_media_id);

            event(new EventDetailsUpdated(
                eventId: $event->id,
                brandId: $event->brand_id,
                slug: $event->slug,
                name: $event->name,
                visibility: $event->visibility->value,
                bannerMediaId: $event->banner_media_id,
                ticketImageMediaId: $event->ticket_image_media_id,
            ));

            if ($rescheduled) {
                event(new EventRescheduled(
                    eventId: $event->id,
                    startsAt: $event->starts_at->format('Y-m-d H:i:s'),
                    endsAt: $event->ends_at->format('Y-m-d H:i:s'),
                    timezone: $event->timezone,
                    brandId: $event->brand_id,
                ));
            }

            // Admission holds this locally so the door can evaluate re-entry
            // offline (ADR-0033); it has no other way to learn it (ADR-0004).
            if ($reentryPolicyChanged) {
                event(new EventReentryPolicyChanged(
                    eventId: $event->id,
                    brandId: $event->brand_id,
                    reentryPolicy: $event->reentry_policy->value,
                ));
            }

            // Registration renders the attendee list off its projection of
            // this switch (ADR-0064 §6) and may not read `events`.
            if ($attendeeListPolicyChanged) {
                event(new EventAttendeeListPolicyChanged(
                    eventId: $event->id,
                    brandId: $event->brand_id,
                    attendeeListVisibility: $event->attendee_list_visibility->value,
                ));
            }

            // Resources draws the public seat plan off its projection of this
            // switch (ADR-0089 §2) and may not read `events`.
            if ($seatNamesPolicyChanged) {
                event(new EventSeatNamesPolicyChanged(
                    eventId: $event->id,
                    brandId: $event->brand_id,
                    seatNamesPublic: $event->seat_names_public,
                    seatNamesAttendees: $event->seat_names_attendees,
                ));
            }

            EventStateChangeRecorded::dispatch('event.updated', $event->id, $event->brand_id);

            if ($days !== null) {
                $this->syncEventDays->handle($event, $days);
            }

            return $event->refresh();
        });
    }

    /**
     * The library tracks who wears a picture so it can refuse to delete one
     * still in use (ADR-0035) — the same bookkeeping `UpdateBrand` keeps for
     * the brand's marks. Recorded under this module's own name.
     */
    private function syncMediaUsage(Event $event, string $usage, ?string $before, ?string $after): void
    {
        if ($before === $after) {
            return;
        }

        if ($before !== null) {
            $this->media->releaseUsage($before, 'event', $usage, $event->id);
        }

        if ($after !== null) {
            $this->media->recordUsage($after, 'event', $usage, $event->id);
        }
    }

    /**
     * A ULID from another brand's library would resolve and render — the
     * library ignores brand scope on read — and vanish the day that brand
     * is deleted (`UpdateBrand::guardOwnedMedia()` says the same).
     */
    private function guardOwnedMedia(string $brandId, ?string $mediaId, string $field): void
    {
        if ($mediaId !== null && ! $this->media->belongsToBrand($mediaId, $brandId)) {
            throw ValidationException::withMessages([
                $field => __('That file belongs to a different brand.'),
            ]);
        }
    }
}
