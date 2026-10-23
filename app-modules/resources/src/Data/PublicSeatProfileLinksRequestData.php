<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;

/**
 * What the public seat plan's seat card asks of the signed-in viewer's profile
 * links (D-RES-18, ADR-0093): the handles on the card. Bounded — a card shows
 * one person, and a client that wants a screenful asks in chunks — and plain
 * strings: a handle is what the cached occupancy printed, nothing else can be
 * one here. Asking for nothing answers nothing.
 */
final class PublicSeatProfileLinksRequestData extends Data
{
    public const int MAX_HANDLES = 25;

    /** An account's handle is 3 to 32 characters; this bounds what a stranger can make us compare. */
    public const int MAX_HANDLE_LENGTH = 64;

    /**
     * @param  list<string>  $handles
     */
    public function __construct(
        public readonly array $handles = [],
    ) {}

    /**
     * Written in full: the nested `handles.*` key has no property to hang an
     * attribute on (`ShapeData::rules()` says why).
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'handles' => ['array', 'max:'.self::MAX_HANDLES],
            'handles.*' => ['string', 'max:'.self::MAX_HANDLE_LENGTH],
        ];
    }
}
