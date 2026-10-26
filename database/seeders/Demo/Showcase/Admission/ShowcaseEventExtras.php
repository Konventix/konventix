<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Admission;

use Database\Seeders\Demo\Showcase\ShowcaseBrandSeeder;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Konventix\Event\Actions\SaveEventHubLayout;
use Konventix\Event\Actions\UpdateEventDetails;
use Konventix\Event\Actions\UpdateVenue;
use Konventix\Event\Data\EventData;
use Konventix\Event\Data\HubLayoutEntryData;
use Konventix\Event\Data\OpeningPeriodData;
use Konventix\Event\Data\UpdateHubLayoutData;
use Konventix\Event\Data\VenueData;
use Konventix\Event\Data\VenuePlaceData;
use Konventix\Event\Enums\ReentryPolicy;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\EventHubLayout;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Hub\HubCatalogue;

/**
 * The event extras the foundation leaves out (SC-A2), all through Event's
 * Actions as `event:showcase-seed`:
 *
 * - the venues' opening times, parking spots, loading zones, entrance point
 *   and picture (`UpdateVenue`), once, on a venue nobody has filled in yet;
 * - the running edition's live hub layout (`SaveEventHubLayout`): every card
 *   Platform's registry knows, in the order a LAN floor reads it;
 * - one event with another re-entry policy (`UpdateEventDetails`): the
 *   Rückblick let everybody in once per day, so its history carries a
 *   refused second entry.
 *
 * The banner is the foundation's (`CreateEvent` with the hero picture on
 * every event); the library holds no second picture that would make a
 * separate ticket image honest.
 */
final class ShowcaseEventExtras
{
    /**
     * The hub's order for a LAN floor: what is on now, the announcements,
     * the next games, then the participant's own things and the rest. Keys
     * the registry does not know are skipped; cards it knows and this list
     * does not name follow, shown.
     *
     * @var list<string>
     */
    public const array HUB_ORDER = [
        'agenda.now-next',
        'content.announcements',
        'competition.next-games',
        'competition.my-competitions',
        'community.shoutbox',
        'resources.my-seat',
        'admission.my-ticket-link',
        'competition.prizes',
        'sponsoring.sponsors',
        'support.help',
    ];

    public function __construct(private readonly HubCatalogue $hub) {}

    /**
     * Arrival details of both venues, only where none are filled in yet: an
     * operator's own edits are never overwritten (exists → skip).
     */
    public function venues(ShowcaseContext $context): void
    {
        $details = [
            ShowcaseBrandSeeder::MAIN_VENUE => fn (Venue $venue): VenueData => $this->withDetails($venue,
                openingTimes: [
                    ...array_map(fn (int $day): OpeningPeriodData => new OpeningPeriodData(dayOfWeek: $day, opensAt: '09:00', closesAt: '22:00'), [1, 2, 3, 4]),
                    new OpeningPeriodData(dayOfWeek: 5, opensAt: '09:00', closesAt: '23:59'),
                    new OpeningPeriodData(dayOfWeek: 6, opensAt: '08:00', closesAt: '23:59'),
                    new OpeningPeriodData(dayOfWeek: 7, opensAt: '08:00', closesAt: '20:00'),
                ],
                parkingSpots: [
                    new VenuePlaceData(label: 'Parkplatz Hafen (P1)', address: 'Hafenstraße 14, 18439 Stralsund', latitude: 54.3156, longitude: 13.0981),
                    new VenuePlaceData(label: 'Parkhaus Am Speicher', address: 'Am Speicher 2, 18439 Stralsund', latitude: 54.3143, longitude: 13.0962),
                ],
                loadingZones: [
                    new VenuePlaceData(label: 'Laderampe an der Rückseite', address: 'Hafenstraße 12 (Zufahrt über den Hof)', latitude: 54.3149, longitude: 13.0979),
                ],
                entry: [54.3153, 13.0971],
                withPicture: true,
                context: $context,
            ),
            ShowcaseBrandSeeder::SECOND_VENUE => fn (Venue $venue): VenueData => $this->withDetails($venue,
                openingTimes: [
                    new OpeningPeriodData(dayOfWeek: 6, opensAt: '08:00', closesAt: '22:00'),
                    new OpeningPeriodData(dayOfWeek: 7, opensAt: '08:00', closesAt: '18:00'),
                ],
                parkingSpots: [
                    new VenuePlaceData(label: 'Schulparkplatz', address: 'Schulweg 1, 17489 Greifswald', latitude: 54.0891, longitude: 13.3809),
                ],
                loadingZones: [],
                entry: null,
                withPicture: false,
                context: $context,
            ),
        ];

        foreach ($context->venues() as $venue) {
            $build = $details[$venue->name] ?? null;
            $untouched = $venue->opening_times->isEmpty() && $venue->parking_spots->isEmpty() && $venue->loading_zones->isEmpty();

            if ($build === null || ! $untouched) {
                continue;
            }

            $context->as('event')->dispatch(UpdateVenue::class, $venue, $build($venue));
        }
    }

    public function prepare(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        match ($showcase->stage) {
            ShowcaseStage::Live => $this->hubLayout($showcase->event, $context),
            ShowcaseStage::Concluded => $this->reentryPolicy($showcase->event, ReentryPolicy::OncePerDay, $context),
            default => null,
        };
    }

    /**
     * Every card and link the registry knows, ordered by {@see self::HUB_ORDER},
     * all shown; the hub stays beside the brand's home page.
     */
    private function hubLayout(Event $event, ShowcaseContext $context): void
    {
        if (EventHubLayout::query()->where('event_id', $event->getKey())->exists()) {
            return;
        }

        $known = array_column($this->hub->entries(), 'key');
        $keys = [
            ...array_values(array_intersect(self::HUB_ORDER, $known)),
            ...array_values(array_diff($known, self::HUB_ORDER)),
        ];

        $context->as('event')->dispatch(SaveEventHubLayout::class, $event, new UpdateHubLayoutData(
            cards: array_map(fn (string $key): HubLayoutEntryData => new HubLayoutEntryData(key: $key, visible: true), $keys),
            hubReplacesHome: false,
        ));
    }

    private function reentryPolicy(Event $event, ReentryPolicy $policy, ShowcaseContext $context): void
    {
        if ($event->reentry_policy === $policy) {
            return;
        }

        $current = EventData::fromModel($event);

        $context->as('event')->dispatch(UpdateEventDetails::class, $event, new EventData(
            name: $current->name,
            slug: $current->slug,
            description: $current->description,
            startsAt: $current->startsAt,
            endsAt: $current->endsAt,
            timezone: $current->timezone,
            visibility: $current->visibility,
            reentryPolicy: $policy,
            predecessorEventId: $current->predecessorEventId,
            bannerMediaId: $current->bannerMediaId,
            ticketImageMediaId: $current->ticketImageMediaId,
            attendeeListVisibility: $current->attendeeListVisibility,
            seatNamesPublic: $current->seatNamesPublic,
            legacySlug: $current->legacySlug,
        ));
    }

    /**
     * The venue as it is, plus the arrival details; the hero picture of the
     * main hall as its only picture where asked.
     *
     * @param  list<OpeningPeriodData>  $openingTimes
     * @param  list<VenuePlaceData>  $parkingSpots
     * @param  list<VenuePlaceData>  $loadingZones
     * @param  array{float, float}|null  $entry
     */
    private function withDetails(
        Venue $venue,
        array $openingTimes,
        array $parkingSpots,
        array $loadingZones,
        ?array $entry,
        bool $withPicture,
        ShowcaseContext $context,
    ): VenueData {
        $current = VenueData::fromModel($venue);
        $picture = $withPicture ? ($context->media()['hero'] ?? null)?->getKey() : null;
        $images = $current->imageMediaIds === [] && $picture !== null ? [$picture] : $current->imageMediaIds;

        return new VenueData(
            name: $current->name,
            addressLine1: $current->addressLine1,
            addressLine2: $current->addressLine2,
            postalCode: $current->postalCode,
            city: $current->city,
            countryCode: $current->countryCode,
            latitude: $current->latitude,
            longitude: $current->longitude,
            accessNotes: $current->accessNotes,
            openingTimes: $openingTimes,
            slug: $current->slug,
            description: $current->description,
            entryLatitude: $entry[0] ?? $current->entryLatitude,
            entryLongitude: $entry[1] ?? $current->entryLongitude,
            seatPlanReference: $current->seatPlanReference,
            publicTransport: $current->publicTransport,
            parkingSpots: $parkingSpots,
            loadingZones: $loadingZones,
            imageMediaIds: $images,
            primaryMediaId: $current->primaryMediaId ?? ($images[0] ?? null),
        );
    }
}
