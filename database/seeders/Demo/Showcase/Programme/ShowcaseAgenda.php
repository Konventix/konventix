<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Programme;

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Konventix\Agenda\Actions\CancelAgendaItem;
use Konventix\Agenda\Actions\PublishAgendaItem;
use Konventix\Agenda\Actions\SaveAgendaItem;
use Konventix\Agenda\Actions\SaveCompetitionSelection;
use Konventix\Agenda\Actions\SaveLocations;
use Konventix\Agenda\Actions\SaveTracks;
use Konventix\Agenda\Data\AgendaItemData;
use Konventix\Agenda\Data\CompetitionEntryData;
use Konventix\Agenda\Data\LocationData;
use Konventix\Agenda\Data\TrackData;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Agenda\Models\CompetitionEntry;
use Konventix\Agenda\Models\Location;
use Konventix\Agenda\Models\ProgrammeCompetition;
use Konventix\Agenda\Models\Track;

/**
 * The programme of every showcase event (Agenda): the tracks Bühne,
 * Turniere and Orga, the event's places, and the items of STORY.md's
 * "Agenda per event".
 *
 * Which programme an event gets follows its stage:
 *
 * - Demo-LAN Vorverkauf and Live: the full three-day programme with a
 *   published item, a draft, a cancelled item, an item open at one end
 *   ("Einlass ab 10:00"), one open at the other ("Frühstück bis 09:00"),
 *   one running past midnight and two items that pause the tournaments
 *   (`stop` at lunch, `slow` at the pizza break, D-AGD-04, competition board
 *   design §8.2). Live gets two more items around the real now, so the hub
 *   card "Jetzt / Gleich" always has something to say.
 * - Rückblick and Archiv: a short history, one item called off.
 * - Planung and Ankündigung: draft items only; nothing public.
 * - Turniertag (abgesagt): a one-day programme, published and then called
 *   off with the event.
 *
 * Phases. `Catalogue` writes tracks, places and items and publishes them
 * (under the past events' clock, so they read like history); `Live` calls
 * the cancelled ones off and adds the now/next items. The competition
 * selection needs the read model Competition's announcements fill
 * (`agenda_competitions`), which another slice writes: it is tried in `Live`,
 * again in `Aftermath` and in `finish()`, and skipped with a note while the
 * read model is empty.
 *
 * Every wall-clock time is the event's own (Europe/Berlin, ADR-0027) and is
 * handed to the Action as an ISO 8601 instant.
 */
final class ShowcaseAgenda
{
    public const string TRACK_STAGE = 'Bühne';

    public const string TRACK_TOURNAMENTS = 'Turniere';

    public const string TRACK_CREW = 'Orga';

    /** @var list<string> */
    private const array TRACKS = [self::TRACK_STAGE, self::TRACK_TOURNAMENTS, self::TRACK_CREW];

    /**
     * Place key => name, in the main hall. The Turniertag's gym names its
     * own, see {@see self::places()}.
     *
     * @var array<string, string>
     */
    private const array HALL_PLACES = [
        'buehne' => 'Hauptbühne',
        'turniere' => 'Turnierbereich',
        'infopoint' => 'Infopoint',
        'kaffeebar' => 'Kaffeebar',
        'foyer' => 'Foyer',
        'halle' => 'Haupthalle',
    ];

    /** @var array<string, string> */
    private const array GYM_PLACES = [
        'buehne' => 'Hallenmitte',
        'turniere' => 'Turnierdesk',
        'infopoint' => 'Anmeldung',
        'kaffeebar' => 'Kiosk',
        'foyer' => 'Eingang',
        'halle' => 'Spielfeld',
    ];

    /**
     * The three-day programme of the live and the presale edition. Times are
     * "HH:MM" on `day` (0 = the first day); `endDay` moves the end to a later
     * day. A missing `from` is an item that only says when it ends, a missing
     * `to` one that only says when it begins.
     *
     * @var list<array<string, mixed>>
     */
    private const array FULL = [
        ['day' => 0, 'from' => '10:00', 'to' => null, 'track' => 'Orga', 'place' => 'foyer', 'title' => 'Einlass ab 10:00', 'text' => 'Die Halle öffnet. Bitte Ticket und, falls verlangt, einen Ausweis bereithalten.'],
        ['day' => 0, 'from' => '12:00', 'to' => '12:30', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Eröffnung der Demo-LAN', 'text' => 'Begrüßung, Ablauf des Wochenendes und die wichtigsten Regeln.', 'speaker' => 'Das Orga-Team'],
        ['day' => 0, 'from' => '12:30', 'to' => '13:30', 'track' => 'Orga', 'place' => 'infopoint', 'title' => 'Technik-Check und Netzwerk-Sprechstunde', 'text' => 'Probleme mit Kabel, Strom oder Netz? Die Technik hilft am Infopoint.'],
        ['day' => 0, 'from' => '13:30', 'to' => '14:00', 'track' => 'Turniere', 'place' => 'turniere', 'title' => 'Turnierbriefing für alle Teams', 'text' => 'Spielmodus, Zeitplan und Ergebnismeldung. Je Team muss eine Person da sein.'],
        ['day' => 0, 'from' => '15:00', 'to' => '16:30', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Workshop: Kabelmanagement und Netzwerk-Grundlagen', 'text' => 'Wie bekommt man Ordnung unter den Tisch und was bedeuten die Lämpchen am Switch?', 'speaker' => 'Technik-Team'],
        ['day' => 0, 'from' => '18:00', 'to' => '19:00', 'track' => 'Orga', 'place' => 'kaffeebar', 'title' => 'Pizza-Pause', 'text' => 'Pizza für alle an der Kaffeebar. Die Turniere laufen in dieser Stunde mit halber Geschwindigkeit weiter.', 'pause' => ['slow', 0.5]],
        ['day' => 0, 'from' => '19:30', 'to' => '20:30', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Showmatch: Orga gegen Community', 'text' => 'Noch nicht bestätigt, deshalb nicht öffentlich.', 'state' => 'draft'],
        ['day' => 0, 'from' => '22:00', 'to' => '08:00', 'endDay' => 1, 'track' => 'Orga', 'place' => 'halle', 'title' => 'Freies Spielen und Nachtruhezone', 'text' => 'Die Halle bleibt die ganze Nacht offen. In der Nachtruhezone am Rand ist es leise.'],
        ['day' => 1, 'from' => null, 'to' => '09:00', 'track' => 'Orga', 'place' => 'kaffeebar', 'title' => 'Frühstück bis 09:00', 'text' => 'Brötchen, Kaffee und Obst an der Kaffeebar.'],
        ['day' => 1, 'from' => '11:00', 'to' => '12:00', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Vortrag: Barrierefrei spielen', 'text' => 'Was wir bei der Planung von Plätzen, Wegen und Turnieren gelernt haben.', 'speaker' => 'Nele Hartmann'],
        ['day' => 1, 'from' => '12:00', 'to' => '13:30', 'track' => 'Orga', 'place' => 'kaffeebar', 'title' => 'Mittagspause', 'text' => 'Alle Turniere pausieren. Danach geht es mit dem Zeitplan weiter.', 'pause' => ['stop', null]],
        ['day' => 1, 'from' => '15:00', 'to' => '16:00', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Bühnenprogramm: Live-Musik', 'text' => 'Ein Set auf der Hauptbühne.', 'state' => 'cancelled', 'reason' => 'Die Band ist erkrankt. Wir suchen Ersatz.'],
        ['day' => 1, 'from' => '16:30', 'to' => '17:30', 'track' => 'Turniere', 'place' => 'buehne', 'title' => 'Teamfotos vor der Bühne', 'text' => 'Alle Teams bekommen ein Foto für die Galerie.'],
        ['day' => 1, 'from' => '19:00', 'to' => '20:00', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Quiz-Abend', 'text' => 'Ideen für den Abend sammelt die Orga noch.', 'state' => 'draft'],
        ['day' => 2, 'from' => '13:00', 'to' => '14:00', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Siegerehrung', 'text' => 'Pokale und Preise für alle Turniere.'],
        ['day' => 2, 'from' => '14:00', 'to' => '14:30', 'track' => 'Bühne', 'place' => 'foyer', 'title' => 'Feedback-Runde mit der Orga', 'text' => 'Was lief gut, was nicht? Wird noch geplant.', 'state' => 'draft'],
        ['day' => 2, 'from' => '14:30', 'to' => '18:00', 'track' => 'Orga', 'place' => 'halle', 'title' => 'Abbau: Alle packen mit an', 'text' => 'Je mehr Hände, desto früher ist die Halle leer.'],
    ];

    /** @var list<array<string, mixed>> */
    private const array PAST = [
        ['day' => 0, 'from' => '10:00', 'to' => null, 'track' => 'Orga', 'place' => 'foyer', 'title' => 'Einlass ab 10:00', 'text' => 'Die Halle öffnet.'],
        ['day' => 0, 'from' => '12:00', 'to' => '12:30', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Eröffnung', 'text' => 'Begrüßung und Ablauf des Wochenendes.', 'speaker' => 'Das Orga-Team'],
        ['day' => 0, 'from' => '15:00', 'to' => '16:30', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Workshop: Kabelmanagement', 'text' => 'Ordnung unter dem Tisch.', 'speaker' => 'Technik-Team'],
        ['day' => 1, 'from' => null, 'to' => '09:00', 'track' => 'Orga', 'place' => 'kaffeebar', 'title' => 'Frühstück bis 09:00', 'text' => 'Brötchen und Kaffee.'],
        ['day' => 1, 'from' => '13:30', 'to' => '14:00', 'track' => 'Turniere', 'place' => 'turniere', 'title' => 'Turnierbriefing', 'text' => 'Spielmodus und Zeitplan für alle Teams.'],
        ['day' => 1, 'from' => '19:00', 'to' => '20:00', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Bühnenprogramm: Live-Musik', 'text' => 'Ein Set auf der Hauptbühne.', 'state' => 'cancelled', 'reason' => 'Die Band hat kurzfristig abgesagt.'],
        ['day' => 2, 'from' => '14:00', 'to' => '14:30', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Siegerehrung', 'text' => 'Pokale für die Turniere.'],
        ['day' => 2, 'from' => '14:30', 'to' => '18:00', 'track' => 'Orga', 'place' => 'halle', 'title' => 'Abbau', 'text' => 'Alle packen mit an.'],
    ];

    /** @var list<array<string, mixed>> */
    private const array DRAFTS = [
        ['day' => 0, 'from' => '12:00', 'to' => '12:30', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Eröffnung', 'text' => 'Ablauf noch offen.', 'state' => 'draft'],
        ['day' => 0, 'from' => '15:00', 'to' => '16:30', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Workshop (Thema offen)', 'text' => 'Wir suchen noch eine Referentin oder einen Referenten.', 'state' => 'draft'],
        ['day' => 1, 'from' => '13:30', 'to' => '14:00', 'track' => 'Turniere', 'place' => 'turniere', 'title' => 'Turnierbriefing', 'text' => 'Hängt von den Turnieren ab.', 'state' => 'draft'],
        ['day' => 2, 'from' => '14:00', 'to' => '14:30', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Siegerehrung', 'text' => 'Preise werden noch geklärt.', 'state' => 'draft'],
        ['day' => 2, 'from' => '14:30', 'to' => '18:00', 'track' => 'Orga', 'place' => 'halle', 'title' => 'Abbau', 'text' => 'Die Aufbauhelfer sind noch nicht eingeteilt.', 'state' => 'draft'],
    ];

    /** @var list<array<string, mixed>> */
    private const array TOURNAMENT_DAY = [
        ['day' => 0, 'from' => '09:00', 'to' => null, 'track' => 'Orga', 'place' => 'infopoint', 'title' => 'Einlass ab 09:00', 'text' => 'Anmeldung und Teamcheck am Eingang.', 'state' => 'called-off'],
        ['day' => 0, 'from' => '10:00', 'to' => '10:30', 'track' => 'Turniere', 'place' => 'turniere', 'title' => 'Eröffnung und Turnierbriefing', 'text' => 'Ablauf des Tages.', 'state' => 'called-off'],
        ['day' => 0, 'from' => '11:00', 'to' => '17:00', 'track' => 'Turniere', 'place' => 'buehne', 'title' => 'Turnierphase', 'text' => 'Die Gruppenspiele laufen parallel.', 'state' => 'called-off'],
        ['day' => 0, 'from' => '19:00', 'to' => '20:00', 'track' => 'Bühne', 'place' => 'buehne', 'title' => 'Finale und Siegerehrung', 'text' => 'Das große Finale mit Preisverleihung.', 'state' => 'called-off'],
    ];

    /**
     * Tracks, places and items of one event, published where their state
     * says so. Skipped when the event already has tracks, so a second call
     * (a test, a re-run on an event of an earlier run) adds nothing.
     */
    public function catalogue(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $event = $showcase->event;

        if (Track::query()->where('event_id', $event->getKey())->exists()) {
            return;
        }

        $brandId = (string) $context->brand()->getKey();
        $eventId = (string) $event->getKey();
        $venueId = (string) ($showcase->stage === ShowcaseStage::Cancelled ? $context->secondVenue() : $context->mainVenue())->getKey();
        $places = $this->places($showcase->stage);

        $context->as('agenda')->dispatch(SaveTracks::class, $eventId, $brandId, array_map(
            fn (string $name, int $position): TrackData => new TrackData(null, $name, $position),
            self::TRACKS,
            array_keys(self::TRACKS),
        ));
        $context->as('agenda')->dispatch(SaveLocations::class, $eventId, $brandId, array_map(
            fn (string $name, int $position): LocationData => new LocationData(null, $name, $venueId, $position),
            array_values($places),
            range(0, count($places) - 1),
        ));

        $tracks = Track::query()->where('event_id', $eventId)->pluck('id', 'name')->all();
        $locations = Location::query()->where('event_id', $eventId)->pluck('id', 'name')->all();
        $first = $this->firstDay($showcase);

        foreach ($this->plan($showcase->stage) as $definition) {
            $item = $this->save($context, $eventId, $brandId, $definition, $first, $tracks, $locations, $places);

            if (($definition['state'] ?? 'published') !== 'draft') {
                $context->as('agenda')->dispatch(PublishAgendaItem::class, $item);
            }
        }
    }

    /**
     * What happens while the event runs: items are called off, the live
     * edition gets its now/next items, and the competitions are selected
     * into the programme once Competition has announced them.
     */
    public function live(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $eventId = (string) $showcase->event->getKey();

        foreach ($this->plan($showcase->stage) as $definition) {
            $state = $definition['state'] ?? 'published';

            if ($state !== 'cancelled' && $state !== 'called-off') {
                continue;
            }

            $item = AgendaItem::query()->where('event_id', $eventId)->where('title', $definition['title'])->first();

            if ($item !== null) {
                $context->as('agenda')->dispatch(
                    CancelAgendaItem::class,
                    $item,
                    $state === 'called-off' ? 'Der Turniertag wurde abgesagt, die Halle steht nicht zur Verfügung.' : (string) ($definition['reason'] ?? ''),
                );
            }
        }

        if ($showcase->stage === ShowcaseStage::Live) {
            $this->nowAndNext($context, $showcase);
        }

        $this->selectCompetitions($context, $showcase);
    }

    /**
     * Puts the event's announced competitions into its programme, under the
     * track Turniere. Additive: what the selection already holds stays where
     * it is, an announced competition it lacks is appended, and nothing is
     * written when nothing is missing (the editor's save replaces the whole
     * set, so the existing entries travel with the new ones). True when the
     * event has a selection afterwards; false while Agenda's read model
     * holds no competition of the event yet.
     */
    public function selectCompetitions(ShowcaseContext $context, ShowcaseEvent $showcase): bool
    {
        $eventId = (string) $showcase->event->getKey();

        $competitions = ProgrammeCompetition::query()
            ->where('event_id', $eventId)
            ->orderBy('starts_at')
            ->orderBy('name')
            ->get();

        if ($competitions->isEmpty()) {
            return false;
        }

        $selected = CompetitionEntry::query()->where('event_id', $eventId)->orderBy('position')->get();
        $missing = $competitions
            ->reject(fn (ProgrammeCompetition $competition): bool => $selected->contains('competition_id', $competition->competition_id))
            ->values();

        if ($missing->isEmpty()) {
            return true;
        }

        $track = Track::query()->where('event_id', $eventId)->where('name', self::TRACK_TOURNAMENTS)->first();
        $trackId = $track?->getKey() === null ? null : (string) $track->getKey();
        $next = $selected->isEmpty() ? 0 : (int) $selected->max('position') + 1;

        $context->as('agenda')->dispatch(
            SaveCompetitionSelection::class,
            $eventId,
            (string) $context->brand()->getKey(),
            [
                ...$selected->map(fn (CompetitionEntry $entry): CompetitionEntryData => new CompetitionEntryData(
                    (string) $entry->competition_id,
                    $entry->track_id === null ? null : (string) $entry->track_id,
                    (int) $entry->position,
                ))->values()->all(),
                ...$missing->map(fn (ProgrammeCompetition $competition, int $index): CompetitionEntryData => new CompetitionEntryData(
                    (string) $competition->competition_id,
                    $trackId,
                    $next + $index,
                ))->all(),
            ],
        );

        return true;
    }

    /**
     * "Jetzt / Gleich": one item that began half an hour before the last
     * half hour mark and runs for ninety minutes, and one that follows. Both
     * hang off the real now, so the hub card of the running edition has
     * an answer whenever the seed ran. Nothing is added when the event
     * already has an item named like this (a repeated call).
     */
    private function nowAndNext(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $eventId = (string) $showcase->event->getKey();
        $brandId = (string) $context->brand()->getKey();
        $tracks = Track::query()->where('event_id', $eventId)->pluck('id', 'name')->all();
        $locations = Location::query()->where('event_id', $eventId)->pluck('id', 'name')->all();
        $now = $context->clock()->realNow()->setTimezone(ShowcaseStage::TIMEZONE);
        $anchor = $now->setTime((int) $now->format('H'), $now->minute >= 30 ? 30 : 0);

        $items = [
            ['title' => 'Offenes Spielen und Setup-Rundgang', 'text' => 'Die Orga dreht eine Runde durch die Reihen und schaut sich eure Setups an.', 'from' => $anchor->subMinutes(30), 'to' => $anchor->addMinutes(60), 'track' => self::TRACK_CREW, 'place' => self::HALL_PLACES['halle']],
            ['title' => 'Pizza-Nachschub an der Kaffeebar', 'text' => 'Frisch aus dem Ofen, solange der Vorrat reicht.', 'from' => $anchor->addMinutes(60), 'to' => $anchor->addMinutes(120), 'track' => self::TRACK_CREW, 'place' => self::HALL_PLACES['kaffeebar']],
        ];

        foreach ($items as $item) {
            if (AgendaItem::query()->where('event_id', $eventId)->where('title', $item['title'])->exists()) {
                continue;
            }

            $saved = $context->as('agenda')->dispatch(SaveAgendaItem::class, $eventId, $brandId, new AgendaItemData(
                id: null,
                title: $item['title'],
                description: $item['text'],
                trackId: isset($tracks[$item['track']]) ? (string) $tracks[$item['track']] : null,
                locationId: isset($locations[$item['place']]) ? (string) $locations[$item['place']] : null,
                locationNote: null,
                speaker: null,
                startsAt: $item['from']->toIso8601String(),
                endsAt: $item['to']->toIso8601String(),
            ));
            $context->as('agenda')->dispatch(PublishAgendaItem::class, $saved);
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $tracks  name => id
     * @param  array<string, mixed>  $locations  name => id
     * @param  array<string, string>  $places  key => name
     */
    private function save(ShowcaseContext $context, string $eventId, string $brandId, array $definition, CarbonImmutable $first, array $tracks, array $locations, array $places): AgendaItem
    {
        $day = (int) $definition['day'];
        $from = $definition['from'] ?? null;
        $to = $definition['to'] ?? null;
        $pause = $definition['pause'] ?? null;
        $trackName = (string) $definition['track'];
        $placeName = $places[(string) $definition['place']] ?? null;

        /** @var AgendaItem */
        return $context->as('agenda')->dispatch(SaveAgendaItem::class, $eventId, $brandId, new AgendaItemData(
            id: null,
            title: (string) $definition['title'],
            description: (string) ($definition['text'] ?? ''),
            trackId: isset($tracks[$trackName]) ? (string) $tracks[$trackName] : null,
            locationId: $placeName !== null && isset($locations[$placeName]) ? (string) $locations[$placeName] : null,
            locationNote: null,
            speaker: isset($definition['speaker']) ? (string) $definition['speaker'] : null,
            startsAt: is_string($from) ? $this->instant($first, $day, $from) : null,
            endsAt: is_string($to) ? $this->instant($first, (int) ($definition['endDay'] ?? $day), $to) : null,
            competitionPause: is_array($pause) ? (string) $pause[0] : null,
            competitionPauseFactor: is_array($pause) && $pause[1] !== null ? (float) $pause[1] : null,
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function plan(ShowcaseStage $stage): array
    {
        return match ($stage) {
            ShowcaseStage::Presale, ShowcaseStage::Live => self::FULL,
            ShowcaseStage::Archived, ShowcaseStage::Concluded => self::PAST,
            ShowcaseStage::Planning, ShowcaseStage::Announced => self::DRAFTS,
            ShowcaseStage::Cancelled => self::TOURNAMENT_DAY,
        };
    }

    /**
     * @return array<string, string>
     */
    private function places(ShowcaseStage $stage): array
    {
        return $stage === ShowcaseStage::Cancelled ? self::GYM_PLACES : self::HALL_PLACES;
    }

    /**
     * The first event day at midnight, a wall clock in the event's zone.
     */
    private function firstDay(ShowcaseEvent $showcase): CarbonImmutable
    {
        return CarbonImmutable::instance($showcase->event->startsAtInstant())
            ->setTimezone(ShowcaseStage::TIMEZONE)
            ->startOfDay();
    }

    private function instant(CarbonImmutable $first, int $day, string $time): string
    {
        [$hour, $minute] = array_map(intval(...), explode(':', $time));

        return $first->addDays($day)->setTime($hour, $minute)->toIso8601String();
    }
}
