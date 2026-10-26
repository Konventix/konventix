<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\EventVisibility;

/**
 * The seven events of the showcase brand, one per lifecycle stage
 * (STORY.md "Events", decision log D-DEMO-02). The case order is the order
 * the orchestrator walks the events in every phase: oldest first.
 *
 * Every date is a wall clock in {@see self::TIMEZONE} (ADR-0027), derived
 * from `$now`, the moment the seed run began ("T" in STORY.md):
 *
 * | Case        | Slug                         | Starts                         | Days | Ends   |
 * |-------------|------------------------------|--------------------------------|------|--------|
 * | Archived    | `demo-lan-archiv`            | T − 2 years, 10:00             | 3    | 18:00  |
 * | Concluded   | `demo-lan-rueckblick`        | T − 4 months, 10:00            | 3    | 18:00  |
 * | Live        | `demo-lan-live-<Ymd>`        | yesterday 10:00                | 3    | tomorrow 18:00 |
 * | Presale     | `demo-lan-vorverkauf`        | T + 6 weeks, next Friday 10:00 | 3    | 18:00  |
 * | Announced   | `demo-lan-ankuendigung`      | T + 8 months, 10:00            | 3    | 18:00  |
 * | Planning    | `demo-lan-planung`           | T + 14 months, 10:00           | 3    | 18:00  |
 * | Cancelled   | `demo-turniertag-abgesagt`   | T + 3 weeks, 10:00             | 1    | 22:00  |
 *
 * The live edition's slug and name carry its start date, because a re-run
 * on a later day concludes it and adds a fresh one (D-DEMO-03); every other
 * slug is fixed and created once.
 */
enum ShowcaseStage: string
{
    case Archived = 'archived';
    case Concluded = 'concluded';
    case Live = 'live';
    case Presale = 'presale';
    case Announced = 'announced';
    case Planning = 'planning';
    case Cancelled = 'cancelled';

    /** Every showcase date is a wall clock in this zone (ADR-0027). */
    public const string TIMEZONE = 'Europe/Berlin';

    /** The prefix every live edition's slug starts with. */
    public const string LIVE_SLUG_PREFIX = 'demo-lan-live-';

    /**
     * The event's slug. Only the live edition's depends on its start.
     */
    public function slug(CarbonInterface $startsAt): string
    {
        return match ($this) {
            self::Archived => 'demo-lan-archiv',
            self::Concluded => 'demo-lan-rueckblick',
            self::Live => self::LIVE_SLUG_PREFIX.$startsAt->format('Ymd'),
            self::Presale => 'demo-lan-vorverkauf',
            self::Announced => 'demo-lan-ankuendigung',
            self::Planning => 'demo-lan-planung',
            self::Cancelled => 'demo-turniertag-abgesagt',
        };
    }

    /**
     * The event's German name. Only the live edition's depends on its start.
     */
    public function eventName(CarbonInterface $startsAt): string
    {
        return match ($this) {
            self::Archived => 'Demo-LAN Archiv',
            self::Concluded => 'Demo-LAN Rückblick',
            self::Live => 'Demo-LAN Live '.$startsAt->format('d.m.Y'),
            self::Presale => 'Demo-LAN Vorverkauf',
            self::Announced => 'Demo-LAN Ankündigung',
            self::Planning => 'Demo-LAN Planung',
            self::Cancelled => 'Demo-Turniertag (abgesagt)',
        };
    }

    /**
     * The event description: one or two German sentences saying which stage
     * the event is in and what to look at there.
     */
    public function description(): string
    {
        return match ($this) {
            self::Archived => 'Diese Veranstaltung ist archiviert: ein kleiner Rückblick auf die Demo-LAN von vor zwei Jahren. Zu sehen sind alte Anmeldungen, ein beendetes Turnier, eine Galerie nur für Mitglieder und archivierte News.',
            self::Concluded => 'Diese Veranstaltung ist abgeschlossen: Tickets und Sitzplätze sind gesperrt, die Aufbewahrungsfrist läuft. Schau dir die Turnierergebnisse, die Galerie, die Sponsoren und den Nachbericht an.',
            self::Live => 'Diese Veranstaltung läuft gerade: Einlass, Turniere, Shop, Schichten und Support sind in vollem Gange. Probier den Check-in, das Turnierboard und die Abholungen aus.',
            self::Presale => 'Der Vorverkauf läuft: Ticketarten, Kontingente, Bestellungen, Rabatte und der Sitzplan warten auf dich. Kauf ein Ticket, wähle einen Platz und melde dich zum Turnier an.',
            self::Announced => 'Diese Veranstaltung ist angekündigt: Die Ticketarten sind schon sichtbar, aber noch nicht im Verkauf. Ein Turnier sammelt bereits Interesse.',
            self::Planning => 'Diese Veranstaltung ist noch in Planung und nur in der Konsole sichtbar: Ticketarten, Sitzplan, Teams und Programmpunkte sind Entwürfe.',
            self::Cancelled => 'Dieser Turniertag wurde abgesagt: Die meisten Bestellungen sind erstattet, eine Erstattung steht noch aus, und alle Angemeldeten wurden benachrichtigt.',
        };
    }

    /**
     * The state the event ends up in once the run is over (after Close).
     */
    public function lifecycleState(): EventLifecycleState
    {
        return match ($this) {
            self::Archived => EventLifecycleState::Archived,
            self::Concluded => EventLifecycleState::Concluded,
            self::Live => EventLifecycleState::Running,
            self::Presale => EventLifecycleState::Published,
            self::Announced => EventLifecycleState::Announced,
            self::Planning => EventLifecycleState::Draft,
            self::Cancelled => EventLifecycleState::Cancelled,
        };
    }

    /**
     * The state the event is in while the phases seed it, before Close:
     * everything is seeded while the event is open, because closing locks
     * tickets and seats and closes chat rooms (STORY.md "Order of work").
     */
    public function openState(): EventLifecycleState
    {
        return match ($this) {
            self::Archived, self::Concluded, self::Live => EventLifecycleState::Running,
            self::Presale, self::Cancelled => EventLifecycleState::Published,
            self::Announced => EventLifecycleState::Announced,
            self::Planning => EventLifecycleState::Draft,
        };
    }

    public function visibility(): EventVisibility
    {
        return $this === self::Planning ? EventVisibility::Unlisted : EventVisibility::Public;
    }

    /**
     * Whether the event lies in the past: its phases are seeded under the
     * travelled clock ({@see ShowcaseEvent::momentFor()}).
     */
    public function isPast(): bool
    {
        return $this === self::Archived || $this === self::Concluded;
    }

    public function days(): int
    {
        return $this === self::Cancelled ? 1 : 3;
    }

    /**
     * The event's first day at 10:00, a wall clock in {@see self::TIMEZONE}.
     */
    public function startsAt(CarbonInterface $now): CarbonImmutable
    {
        $today = CarbonImmutable::instance($now)->setTimezone(self::TIMEZONE)->startOfDay();

        $day = match ($this) {
            self::Archived => $today->subYearsNoOverflow(2),
            self::Concluded => $today->subMonthsNoOverflow(4),
            self::Live => $today->subDay(),
            self::Presale => $today->addWeeks(6)->isFriday()
                ? $today->addWeeks(6)
                : $today->addWeeks(6)->next(CarbonInterface::FRIDAY),
            self::Announced => $today->addMonthsNoOverflow(8),
            self::Planning => $today->addMonthsNoOverflow(14),
            self::Cancelled => $today->addWeeks(3),
        };

        return $day->setTime(10, 0);
    }

    /**
     * The event's last day at 18:00 (a one-day event at 22:00), a wall
     * clock in {@see self::TIMEZONE}.
     */
    public function endsAt(CarbonInterface $startsAt): CarbonImmutable
    {
        $lastDay = CarbonImmutable::instance($startsAt)->addDays($this->days() - 1);

        return $this->days() === 1 ? $lastDay->setTime(22, 0) : $lastDay->setTime(18, 0);
    }
}
