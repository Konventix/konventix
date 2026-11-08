<?php

declare(strict_types=1);

namespace Konventix\Event\Publishing;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\EventLanDetails;
use Konventix\Event\Models\LppsBrandSettings;
use Konventix\Event\Models\Venue;
use Konventix\Event\Queries\PublicEventsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Sales\EventCapacity;
use Konventix\Platform\Sales\PublicTicketOffer;
use Konventix\Platform\Sales\PublicTicketOffers;
use Konventix\Platform\Sales\TicketAvailability;

/**
 * A brand's LAN Party Publishing Standard v2 document (D-PUB-01, D-PUB-02,
 * ADR-0100, #757): one organisation, the venues of its listed events, each
 * venue's events with their tickets. Public data only: it is built from what
 * the brand's public event page already shows, never from a draft, a private
 * event, a person or a ticket type a visitor cannot buy.
 *
 * Which events: the public list's own rule (`PublicEventsQuery`, visibility
 * public and not a draft or archived) narrowed to the states a directory is
 * for, Announced, Published, Running and Cancelled (a cancelled event stays
 * until its end, as `EventCancelled`), whose end has not passed and that are
 * not marked "not listed". An event with no venue (online-only) cannot sit in
 * the standard's organisation > venue > event hierarchy and is left out, as
 * LanCore leaves it out.
 *
 * Times are the organiser's wall clock as promised (ADR-0027), without an
 * offset, as the standard wants. Capacity, tickets and prices are asked of
 * Platform's contracts (`EventCapacity`, `PublicTicketOffers`), the numbers
 * the public page shows; what a contract cannot answer is left out of the
 * document, never guessed.
 */
final class LanPartyDocument
{
    public const string SCHEMA_URL = 'https://raw.githubusercontent.com/jamesread/lan-party-publishing-standard/main/lan-party-publishing-standard-v2.schema';

    private const string LOCAL_FORMAT = 'Y-m-d\TH:i:s';

    private const array LISTED_STATES = [
        EventLifecycleState::Announced,
        EventLifecycleState::Published,
        EventLifecycleState::Running,
        EventLifecycleState::Cancelled,
    ];

    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly BrandUrl $brandUrl,
        private readonly MediaLibrary $media,
        private readonly EventCapacity $capacity,
        private readonly PublicTicketOffers $tickets,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Brand $brand): array
    {
        $origin = $this->brandUrl->baseFor($brand) ?? rtrim(url('/'), '/');
        $settings = LppsBrandSettings::forBrand((string) $brand->getKey());

        return [
            '$schema' => self::SCHEMA_URL,
            'generator' => 'Konventix',
            'organisation' => $this->withoutNulls([
                'apiVersion' => 2,
                'apiType' => 'Organisation',
                'publisherUniqueId' => (string) $brand->getKey(),
                'name' => $brand->name,
                'websiteUrl' => $origin,
                'steamGroupUrl' => $settings->steam_group_url,
                'discordInviteUrl' => $settings->discord_invite_url,
                'image' => $brand->logo_media_id === null ? null : $this->media->urlFor($brand->logo_media_id),
                'venues' => $this->venues($brand, $origin),
            ]),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function venues(Brand $brand, string $origin): array
    {
        $now = now();

        /** @var list<Event> $events */
        $events = array_values($this->dispatcher
            ->as(Actor::system('event:public'))
            ->query(PublicEventsQuery::class)
            ->whereIn('state', self::LISTED_STATES)
            ->whereDoesntHave('lanDetails', fn (Builder $details) => $details->where('not_listed', true))
            ->with('lanDetails')
            ->get()
            ->filter(fn (Event $event): bool => $event->endsAtInstant()->greaterThan($now))
            ->all());

        /** @var array<string, array{venue: Venue, events: list<Event>}> $byVenue */
        $byVenue = [];

        foreach ($events as $event) {
            $venue = $event->primaryVenue() ?? $event->venues->first();

            if ($venue === null) {
                continue;
            }

            $byVenue[$venue->getKey()]['venue'] = $venue;
            $byVenue[$venue->getKey()]['events'][] = $event;
        }

        uasort($byVenue, fn (array $a, array $b): int => strcmp($a['venue']->name, $b['venue']->name));

        return array_values(array_map(
            fn (array $entry): array => $this->venue($brand, $origin, $entry['venue'], $entry['events']),
            $byVenue,
        ));
    }

    /**
     * @param  list<Event>  $events  ordered by start, as the query delivers them
     * @return array<string, mixed>
     */
    private function venue(Brand $brand, string $origin, Venue $venue, array $events): array
    {
        $country = strtoupper($venue->country_code);

        return $this->withoutNulls([
            'apiVersion' => 2,
            'apiType' => 'Venue',
            'publisherUniqueId' => (string) $venue->getKey(),
            'name' => $venue->name,
            'gpsLatitude' => $venue->latitude === null ? null : (float) $venue->latitude,
            'gpsLongitude' => $venue->longitude === null ? null : (float) $venue->longitude,
            'countryCode' => preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : null,
            'events' => array_map(fn (Event $event): array => $this->event($brand, $origin, $event), $events),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function event(Brand $brand, string $origin, Event $event): array
    {
        $brandId = (string) $brand->getKey();
        $cancelled = $event->state === EventLifecycleState::Cancelled;
        $capacity = $this->capacity->forEvent($brandId, (string) $event->getKey());
        $tickets = $cancelled ? [] : array_map(
            fn (PublicTicketOffer $offer): array => $this->ticket($event, $offer),
            $this->tickets->forEvent($brandId, (string) $event->getKey()),
        );
        $description = $event->description === null ? '' : trim(strip_tags($event->description));

        return $this->withoutNulls([
            'apiVersion' => 2,
            'apiType' => 'Event',
            'publisherUniqueId' => (string) $event->getKey(),
            'name' => $event->name,
            'url' => $origin.route('event.show', ['event' => $event->slug], absolute: false),
            'eventStatus' => $cancelled ? 'https://schema.org/EventCancelled' : 'https://schema.org/EventScheduled',
            'startDate' => $event->starts_at->format(self::LOCAL_FORMAT),
            'endDate' => $event->ends_at->format(self::LOCAL_FORMAT),
            'maximumAttendeeCapacity' => $capacity?->total,
            'remainingAttendeeCapacity' => $capacity === null ? null : max(0, $capacity->total - $capacity->taken),
            'tickets' => $tickets === [] ? null : $tickets,
            'description' => $description === '' ? null : $description,
            ...$this->lanDetails($event->lanDetails),
        ]);
    }

    /**
     * The LAN details of an event that has a record; an event that never had
     * one says nothing about them (every field is optional in the standard).
     *
     * @return array<string, mixed>
     */
    private function lanDetails(?EventLanDetails $details): array
    {
        if ($details === null) {
            return [];
        }

        return [
            'eventAttendanceMode' => $details->attendance_mode,
            'sleeping' => $details->sleeping,
            'hasShowers' => $details->has_showers,
            'alcoholPolicy' => $details->alcohol_policy,
            'smokingPolicy' => $details->smoking_policy,
            'agePolicy' => $details->age_policy,
            'foodPolicy' => $details->food_policy,
            'networkConnectionMbps' => $details->network_mbps,
            'internetConnectionMbps' => $details->internet_mbps,
            'wifiConnectionMbps' => $details->wifi_mbps,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ticket(Event $event, PublicTicketOffer $offer): array
    {
        return $this->withoutNulls([
            'name' => $offer->name,
            'priceCurrency' => $offer->currency,
            'price' => round((float) $offer->price, 2),
            'availability' => match ($offer->availability) {
                TicketAvailability::BeforeSale => 'https://schema.org/PreSale',
                TicketAvailability::OnSale => 'https://schema.org/InStock',
                TicketAvailability::SoldOut => 'https://schema.org/SoldOut',
                TicketAvailability::SaleOver => 'https://schema.org/Discontinued',
            },
            'availabilityStarts' => $this->local($offer->salesStart, $event),
            'availabilityEnds' => $this->local($offer->salesEnd, $event),
        ]);
    }

    /** An instant as the event's own wall clock, the standard's "as stated by the organiser". */
    private function local(?CarbonInterface $instant, Event $event): ?string
    {
        return $instant?->copy()->setTimezone($event->timezone)->format(self::LOCAL_FORMAT);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function withoutNulls(array $values): array
    {
        return array_filter($values, static fn (mixed $value): bool => $value !== null);
    }
}
