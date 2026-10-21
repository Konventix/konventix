<?php

declare(strict_types=1);

namespace Konventix\Resources\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What a station is for (ADR-0086, D-RES-01). Additive like `ElementKind`: a
 * new type is a new case here, a label and an icon in the editor, and nothing
 * else — the plan document and the projection carry the wire value.
 *
 * `Pickup` is the one other modules act on: Commerce's pickup point of an
 * event is a station of this type (D-COM-25).
 */
#[TypeScript]
enum StationType: string
{
    case Checkin = 'checkin';
    case Infopoint = 'infopoint';
    case TournamentDesk = 'tournament_desk';
    case CoffeeBar = 'coffee_bar';
    case Pickup = 'pickup';

    /**
     * The word a person reads for this type (ADR-0068): the raw value would
     * be English in every locale.
     */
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
}
