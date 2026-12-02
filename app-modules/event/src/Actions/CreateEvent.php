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
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventReentryPolicyChanged;
use Konventix\Event\Events\EventSeatNamesPolicyChanged;
use Konventix\Event\Events\EventStateChangeRecorded;
use Konventix\Event\Models\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Media\MediaLibrary;

/**
 * Creates an event under an explicit brand (SPEC.md "Public contract" —
 * `EventCreated`). The brand ULID is a parameter, not ambient context:
 * creation happens on the operator admin host, which resolves no brand
 * (ADR-0029, same pattern as media uploads).
 *
 * Slug uniqueness is enforced here per brand (the TODO.md gap): the DB
 * index is per brand already, this turns the constraint violation into a
 * form error.
 */
final class CreateEvent implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand, GuardsEventSlugs;

    public function __construct(
        private readonly SyncEventDays $syncEventDays,
        private readonly MediaLibrary $media,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::CreateEvent;
    }

    /**
     * R19: the brand the event is created for must be in the console scope. The subject is a brand id, not a row,
     * so the dispatcher's brand guard never sees it. For a token,
     * `ResolveApiBrand` already refused a brand outside it.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brandId = $arguments['brandId'] ?? $arguments[0] ?? null;

        return is_string($brandId) && $this->mayActOnBrand($actor, $brandId);
    }

    /**
     * @param  list<array{date: string, label: string|null}>  $days
     */
    public function handle(string $brandId, EventData $data, array $days = []): Event
    {
        return DB::transaction(function () use ($brandId, $data, $days): Event {
            $this->guardSlugs($brandId, $data->slug, $data->legacySlug);
            $this->guardOwnedMedia($brandId, $data->bannerMediaId, 'bannerMediaId');
            $this->guardOwnedMedia($brandId, $data->ticketImageMediaId, 'ticketImageMediaId');

            $event = new Event([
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
            ]);
            // Explicit brand, not ambient context (ADR-0029).
            $event->brand_id = $brandId;
            $event->save();

            if ($event->banner_media_id !== null) {
                $this->media->recordUsage($event->banner_media_id, 'event', 'event', $event->id);
            }

            if ($event->ticket_image_media_id !== null) {
                $this->media->recordUsage($event->ticket_image_media_id, 'event', 'event_ticket_image', $event->id);
            }

            event(new EventCreated(
                eventId: $event->id,
                brandId: $event->brand_id,
                slug: $event->slug,
                name: $event->name,
                startsAt: $event->starts_at->format('Y-m-d H:i:s'),
                endsAt: $event->ends_at->format('Y-m-d H:i:s'),
                timezone: $event->timezone,
                predecessorEventId: $event->predecessor_event_id,
                visibility: $event->visibility->value,
                bannerMediaId: $event->banner_media_id,
                ticketImageMediaId: $event->ticket_image_media_id,
            ));

            // Emitted at creation, not only on change: a consumer that hears
            // only about *changes* never learns the policy of an event whose
            // policy was correct from the start (ADR-0033 needs it locally).
            event(new EventReentryPolicyChanged(
                eventId: $event->id,
                brandId: $event->brand_id,
                reentryPolicy: $event->reentry_policy->value,
            ));

            // Same reasoning for the attendee-list switch (ADR-0064 §6):
            // Registration projects it and has no other way to learn it.
            event(new EventAttendeeListPolicyChanged(
                eventId: $event->id,
                brandId: $event->brand_id,
                attendeeListVisibility: $event->attendee_list_visibility->value,
            ));

            // And for the seat-plan names switch (ADR-0089 §2): Resources
            // projects it and has no other way to learn it.
            event(new EventSeatNamesPolicyChanged(
                eventId: $event->id,
                brandId: $event->brand_id,
                seatNamesPublic: $event->seat_names_public,
                seatNamesAttendees: $event->seat_names_attendees,
            ));

            EventStateChangeRecorded::dispatch('event.created', $event->id, $event->brand_id);

            if ($days !== []) {
                return $this->syncEventDays->handle($event, $days);
            }

            return $event->refresh();
        });
    }

    /**
     * Mirrors `UpdateEventDetails::guardOwnedMedia()`.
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
