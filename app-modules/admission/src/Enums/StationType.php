<?php

declare(strict_types=1);

namespace Konventix\Admission\Enums;

/**
 * What kind of station a plan element is, as Admission words it (ADR-0086
 * point 1, D-ADM-09). The cases are the wire values of Resources'
 * `StationType`, which `StationChanged` carries as a string: Admission keeps
 * its own list because it may not import another module's enums (ADR-0004), and
 * the read model stores the string as sent, so a type a later Resources adds is
 * kept and merely shown by its raw value until this list learns it
 * ({@see self::labelOf()}).
 */
enum StationType: string
{
    case Checkin = 'checkin';
    case Infopoint = 'infopoint';
    case TournamentDesk = 'tournament_desk';
    case CoffeeBar = 'coffee_bar';
    case Pickup = 'pickup';

    public function label(): string
    {
        return match ($this) {
            self::Checkin => __('Check-in'),
            self::Infopoint => __('Infopoint'),
            self::TournamentDesk => __('Tournament desk'),
            self::CoffeeBar => __('Coffee bar'),
            self::Pickup => __('Pickup point'),
        };
    }

    /** The word for a stored wire value; an unknown one reads as itself. */
    public static function labelOf(string $type): string
    {
        return self::tryFrom($type)?->label() ?? $type;
    }

    /**
     * Where the type sorts in the Station select: the doors' own kinds first
     * (check-in, then pickup), the rest after.
     */
    public static function rankOf(string $type): int
    {
        return match ($type) {
            self::Checkin->value => 0,
            self::Pickup->value => 1,
            default => 2,
        };
    }
}
