<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Konventix\Event\Actions\AnnounceEvent;
use Konventix\Event\Actions\ArchiveEvent;
use Konventix\Event\Actions\AssignVenue;
use Konventix\Event\Actions\CancelEvent;
use Konventix\Event\Actions\ConcludeEvent;
use Konventix\Event\Actions\CreateEvent;
use Konventix\Event\Actions\PublishEvent;
use Konventix\Event\Actions\SaveEventLanDetails;
use Konventix\Event\Actions\StartEvent;
use Konventix\Event\Data\EventData;
use Konventix\Event\Data\LanDetailsData;
use Konventix\Event\Enums\AttendeeListVisibility;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\EventVisibility;
use Konventix\Event\Enums\ReentryPolicy;
use Konventix\Event\Models\Event;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * The seven showcase events (D-DEMO-02): created through the Event Actions
 * as `event:showcase-seed`, taken to their open state before the phases,
 * and closed by {@see self::close()} between `Live` and `Aftermath`.
 *
 * Created only when their slug does not exist yet; only events created in a
 * run go through that run's phases. The live edition rolls over
 * (D-DEMO-03): a run first concludes every running live edition whose end
 * has passed, and adds a new one when no running edition covers the real
 * now.
 *
 * Clocks of the transitions. Past events: created and published at S − 90
 * days, started at S, concluded at E + 1 hour, the archived edition
 * archived at E + 30 days. The live edition: created and published at
 * S − 30 days, started at S (yesterday 10:00), so its history reads in
 * order. Every other event on the real clock, the Turniertag cancelled at
 * the real now.
 */
final class ShowcaseEventSeeder
{
    /** Free text like the console's prompt (`CancelEvent`); a venue problem is the honest classic. */
    public const string CANCELLATION_REASON = 'venue-unavailable';

    /**
     * German weekday names by ISO day number, the event days' labels.
     *
     * @var array<int, string>
     */
    private const array WEEKDAYS = [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag'];

    /** The archived edition is archived a month after it ended. */
    private const int ARCHIVED_DAYS_AFTER_END = 30;

    public function __construct(private readonly ActionDispatcher $dispatcher) {}

    /**
     * Concludes every running live edition whose end has passed, at an hour
     * after its end (or the real now, if that is still ahead). Run inside
     * the brand.
     *
     * @return list<string> the slugs it concluded
     */
    public function concludeEndedLiveEditions(ShowcaseClock $clock): array
    {
        $now = $clock->realNow();

        return array_values($this->liveEditions()
            ->filter(fn (Event $edition): bool => $edition->state === EventLifecycleState::Running
                && CarbonImmutable::instance($edition->endsAtInstant())->lessThanOrEqualTo($now))
            ->map(function (Event $edition) use ($clock, $now): string {
                $concludedAt = CarbonImmutable::instance($edition->endsAtInstant())->addHour();

                $clock->at($concludedAt->min($now), fn () => $this->event()->dispatch(ConcludeEvent::class, $edition));

                return $edition->slug;
            })
            ->all());
    }

    /**
     * Creates the events of STORY.md that do not exist yet, in their open
     * states, oldest first. Run inside the brand.
     *
     * @return list<ShowcaseEvent> the events this run created
     */
    public function createMissing(ShowcaseContext $context, CarbonImmutable $now): array
    {
        $created = [];

        foreach (ShowcaseStage::cases() as $stage) {
            if ($stage === ShowcaseStage::Live && $this->liveEditionCovers($context->clock()->realNow())) {
                continue;
            }

            $startsAt = $stage->startsAt($now);
            $slug = $stage->slug($startsAt);

            if (Event::query()->where('slug', $slug)->exists()) {
                continue;
            }

            $created[] = new ShowcaseEvent($this->open($context, $stage, $startsAt), $stage);
            $context->note("Created {$slug} ({$stage->openState()->value}).");
        }

        return $created;
    }

    /**
     * The closing transitions (the `Close` phase): conclude the concluded
     * edition, conclude and archive the archived one, cancel the Turniertag.
     * Every other stage stays in its open state.
     */
    public function close(ShowcaseEvent $showcase, ShowcaseClock $clock): void
    {
        $event = $showcase->event;

        match ($showcase->stage) {
            ShowcaseStage::Concluded => $clock->at(
                $showcase->momentFor(ShowcasePhase::Close),
                fn () => $this->event()->dispatch(ConcludeEvent::class, $event),
            ),
            ShowcaseStage::Archived => $this->concludeAndArchive($showcase, $clock),
            ShowcaseStage::Cancelled => $clock->real(
                fn () => $this->event()->dispatch(CancelEvent::class, $event, self::CANCELLATION_REASON),
            ),
            default => null,
        };
    }

    /**
     * Every showcase event of the brand, oldest first: the six fixed slugs
     * and every live edition. Run inside the brand.
     *
     * @return Collection<int, Event>
     */
    public function all(CarbonImmutable $now): Collection
    {
        $fixed = array_map(
            fn (ShowcaseStage $stage): string => $stage->slug($stage->startsAt($now)),
            array_filter(ShowcaseStage::cases(), fn (ShowcaseStage $stage): bool => $stage !== ShowcaseStage::Live),
        );

        return Event::query()
            ->where(fn (Builder $query): Builder => $query
                ->whereIn('slug', array_values($fixed))
                ->orWhere('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%'))
            ->orderBy('starts_at')
            ->get();
    }

    private function open(ShowcaseContext $context, ShowcaseStage $stage, CarbonImmutable $startsAt): Event
    {
        $endsAt = $stage->endsAt($startsAt);
        $venue = $stage === ShowcaseStage::Cancelled ? $context->secondVenue() : $context->mainVenue();
        $setUpAt = match (true) {
            $stage->isPast() => $startsAt->subDays(90),
            $stage === ShowcaseStage::Live => $startsAt->subDays(30),
            default => null,
        };

        $event = $context->clock()->at($setUpAt, function () use ($context, $stage, $startsAt, $endsAt, $venue): Event {
            /** @var Event $event */
            $event = $this->event()->dispatch(
                CreateEvent::class,
                $context->brand()->getKey(),
                $this->data($context, $stage, $startsAt, $endsAt),
                $this->days($startsAt, $endsAt),
            );

            $this->event()->dispatch(AssignVenue::class, $event, $venue, true);

            // The demo LAN's details for the LAN directory document (D-PUB-01,
            // #757): in person, shared rooms and camping, a fixed-wire network.
            $this->event()->dispatch(SaveEventLanDetails::class, $event, new LanDetailsData(
                notListed: false,
                attendanceMode: 1,
                sleeping: 12,
                hasShowers: true,
                alcoholPolicy: 1,
                smokingPolicy: 2,
                agePolicy: 5,
                foodPolicy: 4,
                networkMbps: 1000,
                internetMbps: 250,
                wifiMbps: 300,
            ));

            match ($stage->openState()) {
                EventLifecycleState::Announced => $this->event()->dispatch(AnnounceEvent::class, $event),
                EventLifecycleState::Draft => null,
                default => $this->event()->dispatch(PublishEvent::class, $event),
            };

            return $event;
        });

        if ($stage->openState() === EventLifecycleState::Running) {
            $context->clock()->at(
                $stage->isPast() || $stage === ShowcaseStage::Live ? $startsAt : null,
                fn () => $this->event()->dispatch(StartEvent::class, $event),
            );
        }

        return $event;
    }

    private function data(ShowcaseContext $context, ShowcaseStage $stage, CarbonImmutable $startsAt, CarbonImmutable $endsAt): EventData
    {
        $visibility = $stage->visibility();

        return new EventData(
            name: $stage->eventName($startsAt),
            slug: $stage->slug($startsAt),
            description: $stage->description(),
            startsAt: $startsAt->format('Y-m-d H:i:s'),
            endsAt: $endsAt->format('Y-m-d H:i:s'),
            timezone: ShowcaseStage::TIMEZONE,
            visibility: $visibility,
            reentryPolicy: ReentryPolicy::Unlimited,
            bannerMediaId: ($context->media()['hero'] ?? null)?->getKey(),
            // Like DemoEventSeeder: the attendee list and the names on the
            // seat plan are on for every public event (ADR-0064, ADR-0089:
            // off by default, the operator switches them on per event).
            attendeeListVisibility: $visibility === EventVisibility::Public
                ? AttendeeListVisibility::Public
                : AttendeeListVisibility::Off,
            seatNamesPublic: $visibility === EventVisibility::Public,
        );
    }

    /**
     * One row per calendar day, labelled with its German weekday.
     *
     * @return list<array{date: string, label: string|null}>
     */
    private function days(CarbonImmutable $startsAt, CarbonImmutable $endsAt): array
    {
        $days = [];

        for ($day = $startsAt->startOfDay(); $day->lessThanOrEqualTo($endsAt); $day = $day->addDay()) {
            $days[] = ['date' => $day->toDateString(), 'label' => self::WEEKDAYS[$day->dayOfWeekIso]];
        }

        return $days;
    }

    private function concludeAndArchive(ShowcaseEvent $showcase, ShowcaseClock $clock): void
    {
        $clock->at(
            $showcase->momentFor(ShowcasePhase::Close),
            fn () => $this->event()->dispatch(ConcludeEvent::class, $showcase->event),
        );

        $clock->at(
            $showcase->endsAt()->addDays(self::ARCHIVED_DAYS_AFTER_END),
            fn () => $this->event()->dispatch(ArchiveEvent::class, $showcase->event),
        );
    }

    /**
     * @return Collection<int, Event>
     */
    private function liveEditions(): Collection
    {
        return Event::query()
            ->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')
            ->orderBy('starts_at')
            ->get();
    }

    private function liveEditionCovers(CarbonImmutable $now): bool
    {
        return $this->liveEditions()->contains(fn (Event $edition): bool => $edition->state === EventLifecycleState::Running
            && CarbonImmutable::instance($edition->startsAtInstant())->lessThanOrEqualTo($now)
            && CarbonImmutable::instance($edition->endsAtInstant())->greaterThan($now));
    }

    private function event(): ActionDispatcher
    {
        return $this->dispatcher->as(Actor::system('event:showcase-seed'));
    }
}
